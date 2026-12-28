<?php

namespace Tests\Feature;

use App\Console\Commands\WorldBosses;
use App\Events\BossChatMessage;
use App\Events\ChatRoomsChanged;
use App\Models\BossEvent;
use App\Models\BossSortie;
use App\Models\Character;
use App\Models\User;
use App\Services\Bosses\Battle;
use App\Services\Bosses\BossChat;
use App\Services\Bosses\Catalog;
use App\Services\Bosses\FairyHealth;
use App\Services\Bosses\RewardRates;
use App\Services\Bosses\Settlement;
use App\Services\TerrainDropBonus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Concerns\WorldFixture;
use Tests\TestCase;

final class WorldBossTest extends TestCase
{
    use WorldFixture {setUp as prepareWorld; }

    private const URL = '/api/world/bosses/';

    private int $start;

    protected function setUp(): void
    {
        $this->prepareWorld();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->start = now()->timestamp;
        DB::statement('ALTER TABLE villages ADD latitude FLOAT DEFAULT 34.5');
        DB::statement('ALTER TABLE villages ADD longitude FLOAT DEFAULT 135.5');
        // 全国の開催一覧には都道府県未設定のマスも含める。
        DB::statement('ALTER TABLE villages ADD prefecture_id INTEGER');
        DB::statement('CREATE TABLE prefectures (id INTEGER PRIMARY KEY, name TEXT, deleted_at DATETIME)');
        (require database_path('migrations/2026_11_01_130600_create_chat_bans_table.php'))->up();
        (require database_path('migrations/2026_12_17_020000_create_boss_templates.php'))->up();
        // 討伐の発言にも通常チャットと同じミュート・通報を適用する。
        (require database_path('migrations/2026_12_18_010000_create_user_moderation_tables.php'))->up();
        // 共通の部屋一覧で村・広場の未読も集約するため、WorldFixture の最小構成に宛先と表示設定を追加する。
        DB::statement('ALTER TABLE chat_messages ADD user_id INTEGER');
        DB::statement('ALTER TABLE chat_messages ADD type INTEGER');
        DB::statement('ALTER TABLE chat_messages ADD target_id INTEGER');
        (require database_path('migrations/2026_12_27_120000_add_chat_room_state.php'))->up();
    }

    private function spawn(int $hp = 60, int $counter = 10, int $end = 3600, int $village = 1): BossEvent
    {
        $rules = ['hp' => $hp, 'counter' => $counter, 'hunt' => 100] + Catalog::templates()['shio'];

        return BossEvent::create(['rules' => $rules, 'hp' => $hp, 'village_id' => $village, 'visible_at' => $this->start, 'starts_at' => $this->start, 'ends_at' => $this->start + $end, 'period' => 900, 'next_at' => $this->start + 900]);
    }

    private function discover(): array
    {
        return $this->getJson(self::URL.'map?south=34.4&north=34.6&west=135.4&east=135.6')->assertOk()->json();
    }

    private function step(int $seconds): void
    {
        $this->travelTo(now()->setTimestamp($this->start + $seconds));
        $this->artisan('world:bosses')->assertSuccessful();
    }

    public function test_boss_rates_use_actual_terrain_and_first_dispatch_without_changing_event_rules(): void
    {
        // ボスの図鑑上の生息地は浅瀬。実際の出現地が平地なので、周辺の平地1マスが有効。
        DB::table('villages')->insert(['id' => 3, 'center_village_id' => 1, 'hex_id' => 'south', 'name' => '南', 'terrain_code' => 'plain']);
        $event = $this->spawn(1);
        $rates = [[85, 14, 0.9, 0.1], [1, 99, 0, 0], [1, 99, 0, 0]];
        $event->update(['rules' => ['rates' => $rates] + $event->rules]);
        $url = self::URL.$event->id;
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        $this->getJson($url)->assertOk()->assertJsonPath('event.rules.terrain_bonus_percent', 5)
            ->assertJsonPath('event.rules.rates.0', [84.25, 14.7, 0.945, 0.105])
            ->assertJsonPath('event.rules.rates.1', [0, 100, 0, 0])
            ->assertJsonPath('event.rules.rates.2', [0, 100, 0, 0]);
        $this->postJson($url.'/sorties', ['character' => 1, 'reference' => (string) Str::uuid()])->assertOk();
        $this->assertSame(5, BossSortie::sole()->stats['terrain_bonus_percent']);
        // 武器がない場合も実際の出現地に応じて基礎攻撃力20に5%を乗算する。
        $this->assertSame(21, BossSortie::sole()->stats['hit']);

        // 派遣後に移籍しても当人の表示と精算は同じ。ほかの参加者向けの開催マスタに補正を混ぜない。
        DB::table('users')->where('id', 1)->update(['village_id' => 2]);
        $this->actingAs(User::findOrFail(1));
        $this->step(3700);
        $this->getJson($url)->assertOk()->assertJsonPath('event.rules.terrain_bonus_percent', 5)
            ->assertJsonCount(7, 'rewards')
            ->assertJsonPath('rewards.1.id', $event->rules['loot'][1]['id'])
            ->assertJsonPath('rewards.6.id', $event->rules['loot'][5]['id']);
        $this->assertSame($rates, $event->refresh()->rules['rates']);
    }

    public function test_boss_attack_uses_first_terrain_multiplier_after_equipment_supply_and_affinity(): void
    {
        // 中心を除く平地2マス。村外に出現したボスにも同じ10%を使う。
        foreach ([3, 4] as $cell) {
            DB::table('villages')->insert(['id' => $cell, 'center_village_id' => 1, 'hex_id' => 'outer'.$cell, 'name' => '周囲'.$cell, 'terrain_code' => 'plain']);
        }
        $event = $this->spawn(500, village: 2);
        $url = self::URL.$event->id;
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        DB::table('characters')->where('id', 1)->update(['specialty' => 2]);
        DB::table('characters')->insert(['id' => 2, 'user_id' => 1, 'village_id' => 1]);
        $ids = DB::table('items')->whereIn('code', ['twig_bow', 'boss_fruit_30'])->pluck('id', 'code');
        Character::findOrFail(1)->equippedItems()->attach($ids['twig_bow'], ['slot_code' => 'weapon']);
        DB::table('user_items')->insert(['user_id' => 1, 'item_id' => $ids['boss_fruit_30'], 'quantity' => 1]);
        $this->getJson($url)->assertOk()->assertJsonPath('event.rules.terrain_bonus_percent', 10);
        $this->postJson($url.'/sorties', ['character' => 1, 'reference' => (string) Str::uuid(),
            'supplies' => ['boss_fruit_30'], 'terrain_bonus_percent' => 99])->assertOk();
        // 地形の前に35.75を丸めると38になる。申告値は使わず、35.75 × 1.10 の最後で切り捨てる。
        $this->assertSame(39, BossSortie::sole()->stats['hit']);
        DB::table('users')->where('id', 1)->update(['village_id' => 2]);
        $this->actingAs(User::findOrFail(1));
        $this->postJson($url.'/sorties', ['character' => 2, 'reference' => (string) Str::uuid()])->assertOk();
        $this->getJson($url.'?status=1')->assertOk()->assertJsonPath('event.rules.terrain_bonus_percent', 10)
            ->assertJsonPath('party.0.stats.hit', 22);
        $this->step(900);
        $this->assertSame([39, 22], BossSortie::orderBy('id')->pluck('damage')->all());
        $this->assertSame(439, $event->refresh()->hp);
    }

    public function test_scheduler_wakes_up_only_when_it_has_work(): void
    {
        // 戦闘後は次回戦闘がなくても、配布・帰着だけで起動できる必要がある。
        $e = $this->spawn(1);
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        $this->postJson(self::URL.$e->id.'/sorties', ['character' => 1, 'reference' => Str::uuid()->toString()])->assertOk();
        $this->assertFalse(WorldBosses::hasDueWork());
        $this->travelTo(now()->setTimestamp($e->next_at));
        $this->assertTrue(WorldBosses::hasDueWork());
        app(Battle::class)->tick($e->id, now()->timestamp);
        $this->assertTrue(WorldBosses::hasDueWork());
        $this->step(900);
        $this->assertFalse(WorldBosses::hasDueWork());
        $this->travelTo(now()->setTimestamp(BossSortie::sole()->returns_at));
        $this->assertTrue(WorldBosses::hasDueWork());
        $this->artisan('world:bosses')->assertSuccessful();
        $this->assertFalse(WorldBosses::hasDueWork());
    }

    public function test_chat_catches_up_across_multiple_pages(): void
    {
        // 差分の先頭と履歴の末尾は、同じ60件制限でも取り出す向きが異なる。
        $url = self::URL.$this->spawn()->id;
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        $this->postJson($url.'/sorties', ['character' => 1, 'reference' => Str::uuid()->toString()])->assertOk();
        DB::table('boss_messages')->insert(array_fill(0, 64, ['event_id' => 1, 'user_id' => 1, 'sent_at' => $this->start, 'body' => '集合']));
        $this->getJson($url.'/chat')->assertOk()->assertJsonPath('lines.0.id', 5);
        $this->getJson($url.'/chat?after=1')->assertOk()->assertJsonPath('lines.0.id', 2)->assertJsonPath('lines.59.id', 61);
        $this->getJson($url.'/chat?after=61')->assertOk()->assertJsonCount(3, 'lines');
    }

    private function returnedParticipant(BossEvent $event, int $userId): void
    {
        // 既に撤退・帰着した妖精の派遣記録。現在参戦中の人数に含まれなくてもチャットには残る。
        $character = DB::table('characters')->insertGetId(['user_id' => $userId, 'village_id' => 1]);
        BossSortie::create([
            'event_id' => $event->id, 'user_id' => $userId, 'character_id' => $character,
            'reference' => (string) Str::uuid(), 'stats' => [], 'hp' => 100, 'hit_limit' => 1,
            'sent_at' => $this->start, 'arrives_at' => $this->start, 'returns_at' => $this->start, 'settled_at' => $this->start,
        ]);
    }

    public function test_main_chat_read_progress_is_scoped_to_each_accessible_room_and_never_moves_backwards(): void
    {
        // 村と広場が同じ中心、発言IDが討伐と重なる場合も、既読位置は別々に管理する。
        $event = $this->spawn();
        $other = $this->spawn(village: 2);
        foreach ([$event, $other] as $boss) {
            $this->returnedParticipant($boss, 1);
            $this->returnedParticipant($boss, 2);
        }
        DB::table('chat_messages')->insert([
            ['id' => 1, 'type' => 2, 'target_id' => 1, 'user_id' => 2],
            ['id' => 2, 'type' => 9, 'target_id' => 1, 'user_id' => 2],
            ['id' => 3, 'type' => 2, 'target_id' => 1, 'user_id' => 2],
            ['id' => 4, 'type' => 2, 'target_id' => 1, 'user_id' => 1],
        ]);
        foreach ([[$event, 2], [$other, 2], [$event, null], [$event, 1]] as [$boss, $author]) {
            DB::table('boss_messages')->insert([
                'event_id' => $boss->id, 'user_id' => $author, 'body' => '集合', 'sent_at' => $this->start,
            ]);
        }
        $rooms = '/api/chat/rooms';
        $read = fn (string $room, int $id) => $this->putJson($rooms.'/read', ['room' => $room, 'message_id' => $id]);
        $this->getJson($rooms.'?history=1')->assertOk()->assertJsonPath('latest.village:1', 3)
            ->assertJsonPath('latest.plaza:1', 2)->assertJsonPath('latest.boss:'.$event->id, 1)
            ->assertJsonPath('latest.boss:'.$other->id, 2);
        $this->assertDatabaseCount('chat_room_reads', 0);
        $read('village:1', 3)->assertOk();
        $read('village:1', 1)->assertOk()->assertJsonPath('message_id', 3);
        $read('plaza:1', 3)->assertForbidden();
        $read('village:1', 4)->assertForbidden();
        $read('boss:'.$event->id, 2)->assertForbidden();
        $read('boss:'.$event->id, 3)->assertForbidden();
        $read('boss:'.$event->id, 1)->assertOk();
        $this->getJson($rooms)->assertOk()->assertJsonPath('reads.village:1', 3)->assertJsonMissingPath('reads.plaza:1')
            ->assertJsonPath('reads.boss:'.$event->id, 1)->assertJsonMissingPath('reads.boss:'.$other->id);

        // ミュートした相手だけの部屋に未読を残さず、閉室後には過去の既読も一覧から外す。
        DB::table('user_mutes')->insert(['user_id' => 1, 'muted_user_id' => 2]);
        $this->getJson($rooms)->assertOk()->assertJsonMissingPath('latest.plaza:1')
            ->assertJsonMissingPath('latest.boss:'.$event->id);
        DB::table('user_mutes')->delete();
        $event->update(['ended_at' => $this->start, 'next_at' => null]);
        $this->travel(6)->hours();
        $read('boss:'.$event->id, 1)->assertForbidden();
        $this->getJson($rooms)->assertOk()->assertJsonMissingPath('reads.boss:'.$event->id);
    }

    public function test_display_preferences_follow_the_account_and_sync_without_changing_participation(): void
    {
        // 初回移行は1端末だけが成功する。あとから起動したアプリの古い設定で上書きしない。
        Event::fake([ChatRoomsChanged::class]);
        $settings = '/api/chat/preferences';
        $rooms = '/api/chat/rooms';
        $this->getJson($rooms)->assertOk()->assertJsonPath('hidden', null);
        $this->putJson($settings, ['initial' => ['normal', 'normal']])->assertOk()->assertJsonPath('hidden', ['normal']);
        Event::assertDispatched(ChatRoomsChanged::class, fn ($event) =>
            array_column($event->broadcastOn(), 'name') === ['private-chat.user.1']);
        $this->putJson($settings, ['initial' => ['global']])->assertOk()->assertJsonPath('hidden', ['normal']);
        $this->putJson($settings, ['room' => 'plaza:1', 'hidden' => true])->assertOk();
        $this->putJson($settings, ['room' => 'normal', 'hidden' => false])->assertOk();
        $this->putJson($settings, ['room' => 'plaza:0', 'hidden' => true])->assertUnprocessable();
        // 保存だけ通って次回以降の履歴を取得できなくなる番号を受け付けない。
        $this->putJson($settings, ['room' => 'direct:9999999999999999999', 'hidden' => true])->assertUnprocessable();
        $this->actingAs(User::findOrFail(1))->getJson($rooms)->assertOk()
            ->assertJsonPath('hidden', ['plaza:1'])->assertJsonPath('plazas.0.village_id', 1);
        $this->putJson($settings, ['room' => 'plaza:1', 'hidden' => false])->assertOk();
        $this->getJson($rooms)->assertOk()->assertJsonPath('hidden', []);

        // 未設定アカウントと「全室表示」を区別し、送信待ちの旧アカウントの操作は拒否する。
        $this->actingAs(User::findOrFail(2))->getJson($rooms)->assertOk()->assertJsonPath('hidden', null);
        $this->withHeader('X-World-User-Id', '1')->putJson($settings, ['room' => 'normal', 'hidden' => true])->assertConflict();
        // 同じ村の別アカウントでも、前のアカウントが見た行は既読にしない。
        $this->putJson($rooms.'/read', ['room' => 'village:1', 'message_id' => 1])->assertConflict();
        $this->assertDatabaseCount('chat_room_reads', 0);
        $this->assertDatabaseCount('chat_display_preferences', 1);
    }

    public function test_main_chat_lists_each_participated_room_once_and_limits_after_filtering(): void
    {
        $first = $this->spawn();
        $second = $this->spawn(village: 2);
        $other = $this->spawn();
        foreach ([$first, $second, $second] as $event) {
            $this->returnedParticipant($event, 1);
        }
        $this->returnedParticipant($second, 2);
        $this->returnedParticipant($other, 2);
        // 一覧の再確認では本文を読まず、すべての履歴を開いたときだけ横断の発言を取得する。
        $rooms = $this->getJson('/api/chat/rooms')->assertOk()->assertJsonPath('boss_messages', [])->json('bosses');
        $this->assertSame([$second->id, $first->id], array_column($rooms, 'id'));
        $this->assertSame('旅先', $rooms[0]['place']);
        $this->assertSame($second->next_at, $rooms[0]['next']);
        $this->assertNull($rooms[0]['until']);

        // 同名でも別開催。参加していない開催とミュートした人の新着で50件の枠を消費しない。
        $messages = [];
        for ($i = 0; $i < 54; $i++) {
            $messages[] = ['event_id' => $i % 2 ? $first->id : $second->id, 'user_id' => 1, 'body' => '集合', 'sent_at' => $this->start];
        }
        $messages[] = ['event_id' => $second->id, 'user_id' => 2, 'body' => '非表示', 'sent_at' => $this->start];
        $messages[] = ['event_id' => $other->id, 'user_id' => 2, 'body' => '別の討伐', 'sent_at' => $this->start];
        DB::table('boss_messages')->insert($messages);
        $this->assertSame(55, BossChat::latest(1)[49]->id);
        DB::table('user_mutes')->insert(['user_id' => 1, 'muted_user_id' => 2]);
        $this->getJson('/api/chat/rooms')->assertOk()->assertJsonPath('boss_messages', []);
        $lines = $this->getJson('/api/chat/rooms?history=1')->assertOk()->json('boss_messages');
        $this->assertSame(range(5, 54), array_column($lines, 'id'));
        $this->assertSame([$second->id, $first->id], array_column(array_slice($lines, 0, 2), 'event_id'));
        // 非表示にした討伐は部屋一覧に残し、横断履歴の件数には含めない。
        $filtered = $this->getJson('/api/chat/rooms?history=1&hidden='.$second->id)
            ->assertOk()->assertJsonCount(2, 'bosses')->assertJsonCount(27, 'boss_messages');
        $this->assertSame([$first->id], array_unique(array_column($filtered->json('boss_messages'), 'event_id')));
        $this->getJson('/api/chat/rooms?hidden=1,x')->assertUnprocessable();

        // 集計待ちは一覧を維持して本文を止める。閉室期限ちょうどからは一覧にも残さない。
        $this->travelTo(now()->setTimestamp($first->next_at));
        $this->assertCount(2, BossChat::rooms(1));
        $this->assertSame([], BossChat::latest(1));
        $this->getJson(self::URL.$first->id.'/chat')->assertStatus(409);
        $first->update(['ended_at' => $first->next_at, 'next_at' => null]);
        $this->assertCount(27, BossChat::latest(1));
        $this->travel(6)->hours();
        $this->assertSame([$second->id], array_column(BossChat::rooms(1), 'id'));
        $this->assertSame([], BossChat::latest(1));
    }

    public function test_boss_chat_broadcasts_committed_messages_once_and_rechecks_mutes_and_closure(): void
    {
        Event::fake([BossChatMessage::class]);
        $event = $this->spawn(end: 900);
        $url = self::URL.$event->id.'/chat';
        $this->postJson($url, ['body' => '見学中'])->assertForbidden();
        foreach ([1, 1, 2] as $userId) {
            $this->returnedParticipant($event, $userId);
        }
        DB::beginTransaction();
        BossChat::record($event->id, $this->start, '未確定', 1);
        DB::rollBack();
        Event::assertNotDispatched(BossChatMessage::class);
        $sent = $this->postJson($url, ['body' => '作戦会議'])->assertOk()->json('lines.0');
        Event::assertDispatchedTimes(BossChatMessage::class, 1);
        $message = Event::dispatched(BossChatMessage::class)->first()[0];
        $this->assertSame('boss-chat-message', $message->broadcastAs());
        $this->assertEquals($sent + ['event_id' => $event->id, 'until' => null], $message->broadcastWith());
        $both = ['private-chat.user.1', 'private-chat.user.2'];
        $this->assertEqualsCanonicalizing($both, array_map(strval(...), $message->broadcastOn()));
        DB::table('user_mutes')->insert(['user_id' => 2, 'muted_user_id' => 1]);
        $this->assertSame(['private-chat.user.1'], array_map(strval(...), $message->broadcastOn()));

        // 同じ定刻を再処理しても閉室案内は1回だけ。発言者のいない案内にはミュートを適用しない。
        $this->travelTo(now()->setTimestamp($event->ends_at));
        $this->assertSame([], $message->broadcastOn());
        app(Battle::class)->tick($event->id, $event->ends_at);
        app(Battle::class)->tick($event->id, $event->ends_at);
        Event::assertDispatchedTimes(BossChatMessage::class, 2);
        $notice = Event::dispatched(BossChatMessage::class)->last()[0];
        $this->assertEqualsCanonicalizing($both, array_map(strval(...), $notice->broadcastOn()));
        $this->assertNull($notice->broadcastWith()['user_id']);
        $this->assertSame($event->ends_at + 21600, $notice->broadcastWith()['until']);
        $this->assertSame($notice->broadcastWith()['until'], BossChat::rooms(2)[0]['until']);
        $this->assertSame([$notice->broadcastWith()['id']], array_column(BossChat::latest(2), 'id'));
        $this->assertDatabaseCount('chat_messages', 0);
        $this->travel(6)->hours();
        $this->assertSame([], $message->broadcastOn());
        $this->assertSame([], $notice->broadcastOn());
        $this->assertSame([], $notice->broadcastWith());
        $this->postJson($url, ['body' => '閉室後'])->assertStatus(410);
    }

    public function test_boss_chat_reports_require_participation_and_mutes_keep_system_lines(): void
    {
        $event = $this->spawn();
        $url = self::URL.$event->id;
        $report = '/api/world/users/2/reports';
        $line = ['event_id' => $event->id, 'sent_at' => $this->start];
        $id = DB::table('boss_messages')->insertGetId($line + ['user_id' => 2, 'body' => '作戦会議']);
        $notice = DB::table('boss_messages')->insertGetId($line + ['user_id' => null, 'body' => '討伐のお知らせ']);
        $payload = ['source' => 'boss', 'reason' => 'spam'];

        // 発言IDと送信者が一致しても、この討伐に参加する前は参照できない。
        $this->postJson($report, $payload + ['message_id' => $id])->assertUnprocessable();
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        $this->postJson($url.'/sorties', ['character' => 1, 'reference' => Str::uuid()->toString()])->assertOk();
        $this->getJson($url.'/chat')->assertOk()->assertJsonPath('lines.0.user_id', 2);
        $this->postJson($report, $payload + ['message_id' => $notice])->assertUnprocessable();

        // 過去の発言を非表示にした後でも、選択済みの対象を通報できる。
        DB::table('user_mutes')->insert(['user_id' => 1, 'muted_user_id' => 2, 'created_at' => now()]);
        $next = DB::table('boss_messages')->insertGetId($line + ['user_id' => 2, 'body' => '続き']);
        foreach (['', '?after='.$id, '?before='.($notice + 1)] as $query) {
            $this->getJson($url.'/chat'.$query)->assertOk()->assertJsonCount(1, 'lines')
                ->assertJsonPath('lines.0.id', $notice)->assertJsonPath('lines.0.user_id', null);
        }
        $this->postJson($report, $payload + ['message_id' => $id])->assertCreated();
        $saved = \App\Models\UserReport::sole();
        // 討伐での発言も参照できることだけ検証し、会話・発言IDは通報に保存しない。
        $this->assertSame('boss', $saved->source);
        $this->assertNull($saved->message_id);
        $this->assertNull($saved->evidence);

        // 参加者でも閉室後に別の発言を添付することはできない。
        $event->update(['ended_at' => $this->start]);
        $this->travel(6)->hours();
        $this->postJson($report, $payload + ['message_id' => $next])->assertUnprocessable();
    }

    public function test_missed_ticks_exact_once_and_warehouse(): void
    {
        $e = $this->spawn();
        $url = self::URL.$e->id;
        $post = ['character' => 1, 'reference' => Str::uuid()->toString()];
        $this->postJson($url.'/sorties', $post)->assertForbidden();
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        $this->getJson($url)->assertOk()->assertJsonPath('fairies.0.hp', 100);
        $this->postJson($url.'/sorties', $post)->assertOk();
        $this->postJson($url.'/sorties', $post)->assertOk();
        $this->postJson('/api/villages/home/expeditions', ['character_id' => 1, 'mode' => 'solo', 'reference' => Str::uuid()->toString()])->assertStatus(409);
        $this->postJson($url.'/chat', ['body' => '集合！'])->assertOk();
        $this->step(3700);
        $this->step(3800);
        $this->assertSame(0, $e->refresh()->hp);
        $this->assertSame($this->start + 2700, $e->ended_at);
        $this->assertDatabaseCount('boss_rounds', 3);
        $this->assertDatabaseCount('boss_sorties', 1);
        $this->assertDatabaseCount('character_exp_awards', 2);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame(7, (int) DB::table('user_items')->sum('quantity'));
        $this->assertSame(80, BossSortie::first()->hp);
        $this->getJson($url)->assertOk()->assertJsonCount(7, 'rewards');
        $this->getJson($url.'/chat')->assertOk()->assertJsonCount(2, 'lines');
        $this->actingAs(User::find(2))->getJson($url.'/chat')->assertForbidden();
        $this->actingAs(User::find(1));
        $this->step(2700 + 21600);
        $this->getJson($url.'/chat')->assertStatus(410);
    }

    public function test_disbanded_station_does_not_cancel_battle_or_duplicate_return_rewards(): void
    {
        // 派遣と帰着でそれぞれ1回だけチャットを更新し、再精算では配信しない。
        Event::fake([ChatRoomsChanged::class]);
        $event = $this->spawn();
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        $this->postJson(self::URL.$event->id.'/sorties', ['character' => 1, 'reference' => (string) Str::uuid()])->assertOk();
        Event::assertDispatchedTimes(ChatRoomsChanged::class, 1);
        // 派遣中に旧駐屯地が廃村。帰着が遅れても帰還先は現在の所属村で、報酬は1回分だけ。
        DB::table('users')->where('id', 1)->update(['village_id' => 2]);
        DB::table('characters')->where('id', 1)->update(['station_lost' => true]);
        $this->step(3700);
        $this->step(3800);
        Event::assertDispatchedTimes(ChatRoomsChanged::class, 2);
        $this->assertDatabaseHas('characters', ['id' => 1, 'village_id' => 2, 'station_lost' => false, 'boss_sortie_id' => null]);
        $this->assertDatabaseCount('character_exp_awards', 2);
        $this->assertSame(7, (int) DB::table('user_items')->sum('quantity'));
    }

    public function test_clockwise_order_caps_cutoff_heal_and_timeout(): void
    {
        $e = $this->spawn(500);
        DB::table('characters')->insert(['user_id' => 1, 'village_id' => 1, 'name' => 'ふたば']);
        $item = DB::table('items')->where('code', 'boss_wing_2')->value('id');
        DB::table('user_items')->insert(['user_id' => 1, 'item_id' => $item, 'quantity' => 1]);
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        $url = self::URL.$e->id.'/sorties';
        foreach ([1, 2] as $id) {
            $this->postJson($url, ['character' => $id, 'reference' => Str::uuid()->toString(), 'supplies' => $id === 1 ? ['boss_wing_2'] : []])->assertOk();
        }
        $this->step(900);
        $this->assertSame(420, $e->refresh()->hp);
        $data = ['action' => 'limit', 'limit' => 1, 'revision' => 1, 'next' => $e->next_at];
        $this->patchJson($url.'/1', $data)->assertOk();
        $this->patchJson($url.'/1', $data)->assertStatus(409);
        $this->travelTo(now()->setTimestamp($this->start + 1800));
        $this->patchJson($url.'/1', ['revision' => 2] + $data)->assertStatus(409);
        $this->step(3700);
        $this->assertSame(300, $e->refresh()->hp);
        $this->assertSame(2, (int) DB::table('user_items')->sum('quantity'));
        $this->assertDatabaseMissing('user_items', ['item_id' => $item]);
        $this->assertDatabaseMissing('character_exp_awards', ['source' => 'boss_win']);
    }

    public function test_ko_retreat_arrival_boundary_and_unused_item_refund(): void
    {
        $e = $this->spawn(21, 150);
        DB::table('characters')->insert([['user_id' => 1, 'village_id' => 1], ['user_id' => 1, 'village_id' => 1]]);
        $item = DB::table('items')->where('code', 'boss_fruit_10')->value('id');
        DB::table('user_items')->insert(['user_id' => 1, 'item_id' => $item, 'quantity' => 1]);
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        foreach ([1, 2, 3] as $id) {
            $this->postJson(self::URL.$e->id.'/sorties', ['character' => $id, 'reference' => Str::uuid()->toString(), 'supplies' => $id === 3 ? ['boss_fruit_10'] : []])->assertOk();
        }
        BossSortie::where('id', '>=', 2)->update(['arrives_at' => $this->start + 900]);
        $this->step(920);
        $this->assertSame([20, 1, 0], BossSortie::orderBy('id')->pluck('damage')->all());
        $this->assertSame([0, 100, 100], BossSortie::orderBy('id')->pluck('hp')->all());
        $this->assertDatabaseHas('user_items', ['item_id' => $item, 'quantity' => 1]);
        $this->assertDatabaseHas('boss_sorties', ['id' => 1, 'reason' => 'defeat']);
    }

    public function test_late_boss_return_precedes_transfer_and_recovers_at_the_old_rate(): void
    {
        $event = $this->spawn(20, village: 2);
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        $this->postJson(self::URL.$event->id.'/sorties', ['character' => 1, 'reference' => (string) Str::uuid()])->assertOk();
        $s = BossSortie::sole();
        $s->update(['damage' => 1, 'hp' => 40, 'returns_at' => $this->start + 100]);
        $user = User::findOrFail(1);
        $settlement = app(Settlement::class);
        $settlement->beforeTransfer($user, $this->start + 99);
        $this->assertNull($s->fresh()->settled_at);
        $at = $this->start + 400;
        // 旧所属の5分は3%ずつ、新所属での1分は1%。同じ精算が届いても戻さない。
        $settlement->beforeTransfer($user, $at);
        $settlement->arrive($s->id, $at + 60);
        $this->assertSame(5600, FairyHealth::units(Character::findOrFail(1), 2, $at + 60, 100));
    }

    public function test_boss_sortie_uses_separate_terrain_and_mastery_discounts_both_ways(): void
    {
        // 派遣先で個人＋地形、戻りの駐屯地で所属村＋地形が効く。
        DB::table('terrains')->where('code', 'plain')->update(['movement_cost' => 10]);
        DB::table('villages')->insert(['id' => 3, 'center_village_id' => 1, 'hex_id' => 'outer', 'name' => '南', 'terrain_code' => 'plain']);
        DB::table('user_hunting_masteries')->insert(['user_id' => 1, 'target_id' => 2, 'mastery_bps' => 1500]);
        DB::table('village_hunting_masteries')->insert(['home_id' => 1, 'target_id' => 1, 'mastery_bps' => 2800]);
        $e = $this->spawn(village: 2);
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        $url = self::URL.$e->id.'/sorties';
        $this->postJson($url, ['character' => 1, 'reference' => Str::uuid()->toString()])->assertOk();
        $s = BossSortie::sole();
        $this->assertSame($this->start + 80, $s->arrives_at);
        $this->getJson('/api/expeditions')->assertOk()->assertJsonPath('bosses.0.route.out_offsets', [1])
            ->assertJsonPath('bosses.0.route.back_offsets', [1]);
        $this->step(82);
        $this->patchJson($url.'/1', ['action' => 'return', 'revision' => 0, 'next' => $e->next_at])->assertOk();
        $this->assertSame($this->start + 82 + 67, $s->refresh()->returns_at);
    }

    public function test_boss_dispatch_beyond_the_hunting_limit_still_requires_a_return_path_and_time(): void
    {
        // 妖精と精霊樹がLv1のまま、従来の収穫範囲を超える4マス先へ討伐に出られる。
        $target = $this->fourCellsAway();
        $e = $this->spawn(end: 900, village: 2);
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        $url = self::URL.$e->id;
        $item = DB::table('items')->where('code', 'boss_fruit_10')->value('id');
        DB::table('user_items')->insert(['user_id' => 1, 'item_id' => $item, 'quantity' => 1]);
        $data = ['character' => 1, 'reference' => (string) Str::uuid(), 'supplies' => ['boss_fruit_10']];

        // 帰路が通れない派遣では消耗品を使わず、出撃記録も作らない。
        $back = DB::table('village_neighbors')->where('hex_id', $target)->sole();
        DB::table('village_neighbors')->where('hex_id', $back->hex_id)->delete();
        $this->getJson($url)->assertOk()->assertJsonMissingPath('fairies.0.seconds');
        $this->postJson($url.'/sorties', $data)->assertConflict();
        DB::table('village_neighbors')->insert((array) $back);
        $this->getJson($url)->assertOk()->assertJsonMissingPath('fairies.0.range')
            ->assertJsonPath('fairies.0.seconds', 10)->assertJsonPath('fairies.0.back', 10);

        // 最終戦に1秒遅れる場合だけ拒否し、定刻ちょうどに到着できれば受け付ける。
        $this->travelTo(now()->setTimestamp($this->start + 891));
        $this->postJson($url.'/sorties', $data)->assertConflict()->assertJsonPath('message', '最終戦に間に合いません。');
        $this->assertDatabaseCount('boss_sorties', 0);
        $this->assertDatabaseHas('user_items', ['item_id' => $item, 'quantity' => 1]);
        $this->travelTo(now()->setTimestamp($this->start + 890));
        $this->postJson($url.'/sorties', $data)->assertOk();
        $this->assertSame($e->ends_at, BossSortie::sole()->arrives_at);
    }

    public function test_active_list_includes_remote_bosses_without_granting_map_access(): void
    {
        // 地図の外でも、出現時刻から終了時刻の直前まで表示。早期討伐済みと予告中は除外する。
        DB::table('prefectures')->insert(['id' => 47, 'name' => '沖縄県']);
        DB::table('villages')->where('id', 2)->update(['latitude' => 26.2, 'longitude' => 127.7, 'prefecture_id' => 47, 'name' => '']);
        $local = $this->spawn();
        $away = $this->spawn(end: 900, village: 2);
        $this->spawn()->update(['starts_at' => $this->start + 1]);
        $this->spawn()->update(['ended_at' => $this->start, 'hp' => 0]);
        $this->spawn()->update(['ends_at' => $this->start]);
        $this->getJson(self::URL.'active')->assertOk()->assertJsonPath('now', $this->start)->assertJsonCount(2, 'events')
            ->assertJsonPath('events.0.id', $away->id)->assertJsonPath('events.0.name', '栄螺鬼')
            ->assertJsonPath('events.0.place', '沖縄県 平地')->assertJsonPath('events.0.hex', 'away')
            ->assertJsonPath('events.0.lat', 26.2)->assertJsonPath('events.0.lng', 127.7)
            ->assertJsonPath('events.0.ends_at', $this->start + 900)->assertJsonPath('events.0.participants', 0)
            ->assertJsonMissingPath('events.0.ticket')->assertJsonMissingPath('events.0.rules')
            ->assertJsonPath('events.1.id', $local->id)->assertJsonPath('events.1.place', '所属村');
        $this->getJson(self::URL.$away->id)->assertForbidden();
        $this->postJson(self::URL.$away->id.'/sorties', ['character' => 1, 'reference' => (string) Str::uuid()])->assertForbidden();
    }

    public function test_active_list_counts_people_once_until_their_last_fairy_heads_back(): void
    {
        // 同じ人が現地と往路に1体ずつ、別の人が往路に1体。帰還を始めた時点で人数から外す。
        $e = $this->spawn();
        DB::table('characters')->insert([['user_id' => 1, 'village_id' => 1], ['user_id' => 2, 'village_id' => 1]]);
        foreach ([1 => 1, 2 => 1, 3 => 2] as $character => $user) {
            BossSortie::create(['event_id' => $e->id, 'user_id' => $user, 'character_id' => $character,
                'reference' => (string) Str::uuid(), 'stats' => [], 'sent_at' => $this->start,
                'arrives_at' => $this->start + ($character === 1 ? 0 : 10), 'hp' => 100, 'hit_limit' => 1]);
        }
        $this->getJson(self::URL.'active')->assertOk()->assertJsonPath('events.0.participants', 2);
        BossSortie::where('user_id', 2)->update(['returns_at' => $this->start + 10]);
        $this->getJson(self::URL.'active')->assertOk()->assertJsonPath('events.0.participants', 1);
        BossSortie::where('user_id', 1)->update(['returns_at' => $this->start, 'settled_at' => $this->start]);
        $this->getJson(self::URL.'active')->assertOk()->assertJsonPath('events.0.participants', 0);
    }

    public function test_map_journey_and_combat_start_only_after_arrival(): void
    {
        $e = $this->spawn(20, village: 2);
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        $this->postJson(self::URL.$e->id.'/sorties', ['character' => 1, 'reference' => Str::uuid()->toString()])->assertOk();
        $s = BossSortie::sole();
        $this->assertGreaterThan($this->start, $s->arrives_at);
        $this->getJson(self::URL.$e->id)->assertOk()->assertJsonMissingPath('party.0.stats.route');
        $this->getJson('/api/expeditions')->assertOk()->assertJsonCount(1, 'bosses')
            ->assertJsonPath('bosses.0.name', '栄螺鬼')->assertJsonPath('bosses.0.target', 'away')
            ->assertJsonPath('bosses.0.route.out', ['home', 'away'])->assertJsonPath('bosses.0.route.back', ['away', 'home'])
            ->assertJsonPath('bosses.0.sent_at', $this->start)->assertJsonPath('bosses.0.arrives_at', $s->arrives_at)
            ->assertJsonPath('bosses.0.next_at', $this->start + 900)->assertJsonPath('bosses.0.return_started_at', null)
            ->assertJsonMissingPath('bosses.0.stats');
        $this->actingAs(User::find(2))->getJson('/api/expeditions')->assertOk()->assertJsonCount(0, 'bosses');
        $this->actingAs(User::find(1));

        // 締切に1秒遅れたら、到着しても次の定刻までは反撃も与ダメージも発生しない。
        $s->update(['arrives_at' => $this->start + 901]);
        $this->step(900);
        $this->step(901);
        $this->assertSame(0, $s->refresh()->damage);
        $this->assertSame(100, $s->hp);
        $this->getJson('/api/expeditions')->assertOk()->assertJsonPath('bosses.0.next_at', $this->start + 1800);
        $this->step(1800);
        $this->assertSame(20, $s->refresh()->damage);
        $this->getJson('/api/expeditions')->assertOk()->assertJsonPath('bosses.0.return_started_at', $this->start + 1800)
            ->assertJsonPath('bosses.0.returns_at', $s->returns_at);
        $this->step(2000);
        $this->getJson('/api/expeditions')->assertOk()->assertJsonCount(0, 'bosses');
    }

    public function test_turning_halfway_through_a_second_cell_charges_only_the_retraced_steps(): void
    {
        // 駐屯地 → 中間 → 討伐先は20＋100秒。70秒で引き返せば中間への半歩10秒と駐屯地への60秒。
        DB::table('terrains')->where('code', 'plain')->update(['movement_cost' => 10]);
        DB::table('villages')->insert(['id' => 3, 'hex_id' => 'middle', 'name' => '中間', 'terrain_code' => 'plain']);
        DB::table('village_neighbors')->where('hex_id', 'home')->update(['neighbor_hex_id' => 'middle']);
        DB::table('village_neighbors')->where('hex_id', 'away')->update(['neighbor_hex_id' => 'middle']);
        DB::table('village_neighbors')->insert([
            ['hex_id' => 'middle', 'neighbor_hex_id' => 'home'],
            ['hex_id' => 'middle', 'neighbor_hex_id' => 'away'],
        ]);
        DB::table('user_hunting_masteries')->insert([
            ['user_id' => 1, 'target_id' => 3, 'mastery_bps' => 8000],
            ['user_id' => 1, 'target_id' => 1, 'mastery_bps' => 4000],
        ]);
        $e = $this->spawn(village: 2);
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        $url = self::URL.$e->id.'/sorties';
        $this->postJson($url, ['character' => 1, 'reference' => Str::uuid()->toString()])->assertOk();
        $this->getJson(self::URL.$e->id)->assertOk()->assertJsonMissingPath('party.0.stats.retrace');
        $this->step(70);
        $this->patchJson($url.'/1', ['action' => 'return', 'revision' => 0, 'next' => $e->next_at])->assertOk();
        $this->getJson('/api/expeditions')->assertOk()->assertJsonPath('bosses.0.arrives_at', $this->start + 120)
            ->assertJsonPath('bosses.0.returns_at', $this->start + 140)
            ->assertJsonPath('bosses.0.route.turn_offsets', [0.75, 1])->assertJsonPath('bosses.0.route.turn_from', 0.875);
    }

    public function test_early_turn_preserves_the_walked_distance_also_for_existing_sorties(): void
    {
        $e = $this->spawn(village: 2);
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        $url = self::URL.$e->id.'/sorties';
        $this->postJson($url, ['character' => 1, 'reference' => Str::uuid()->toString()])->assertOk();
        $this->step(4);
        $this->patchJson($url.'/1', ['action' => 'return', 'revision' => 0, 'next' => $e->next_at])->assertOk();
        $s = BossSortie::sole();
        $this->assertGreaterThan($this->start + 4, $s->arrives_at);
        $this->assertSame($this->start + 4, $s->stats['return_started_at']);
        $journey = $this->getJson('/api/expeditions')->assertOk()->assertJsonPath('bosses.0.return_started_at', $this->start + 4)->json('bosses.0');

        // 経路を保存する前から進行していた派遣も、再読み込みで消えない。
        $s->update(['stats' => array_diff_key($s->stats, ['route' => true, 'return_started_at' => true])]);
        $this->assertSame($journey, $this->getJson('/api/expeditions')->assertOk()->json('bosses.0'));
    }

    public function test_candidate_recovers_on_server_minute_and_can_be_dispatched(): void
    {
        // 開いた時点で49%。状況だけを取得しても回復時刻はずれない。
        $event = $this->spawn();
        $url = self::URL.$event->id;
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        Character::whereKey(1)->update(['hp_units' => 4900, 'hp_since' => $this->start]);
        $this->getJson($url)->assertOk()->assertJsonPath('fairies.0.hp', 49)
            ->assertJsonPath('fairies.0.next_recovery_at', $this->start + 60);
        $this->step(59);
        $this->getJson($url.'?status=1')->assertOk()->assertJsonMissingPath('fairies');
        $this->postJson($url.'/sorties', ['character' => 1, 'reference' => (string) Str::uuid()])->assertConflict();
        $this->step(60);
        $this->getJson($url)->assertOk()->assertJsonPath('fairies.0.hp', 52)
            ->assertJsonPath('fairies.0.next_recovery_at', $this->start + 120);
        $this->postJson($url.'/sorties', ['character' => 1, 'reference' => (string) Str::uuid()])->assertOk();
    }

    public function test_lazy_hp_and_healing_retry(): void
    {
        $f = Character::first();
        $f->hp_units = 0;
        $f->hp_since = $this->start;
        $f->save();
        $this->assertSame(600, FairyHealth::units($f, 1, $this->start + 179, 100));
        $this->assertSame(200, FairyHealth::units($f, 2, $this->start + 179, 100));
        $item = DB::table('items')->where('code', 'boss_heal_30')->value('id');
        DB::table('user_items')->insert(['user_id' => 1, 'item_id' => $item, 'quantity' => 2]);
        $data = ['revision' => 0, 'code' => 'boss_heal_30'];
        $this->postJson(self::URL.'base/1', $data)->assertOk()->assertJsonPath('fairies.0.hp', 30);
        $this->postJson(self::URL.'base/1', $data)->assertStatus(409);
        $this->assertDatabaseHas('user_items', ['item_id' => $item, 'quantity' => 1]);
    }

    // 設定画面側でも実際の受付条件とスナップショットを検証する。
    public function test_boss_names_and_materials_stay_together_without_replacing_custom_labels(): void
    {
        $names = ['tomori' => '衣蛸', 'shio' => '栄螺鬼', 'gonta' => '山童', 'yuki' => '烏天狗'];
        $templates = Catalog::templates();
        foreach ($names as $code => $name) {
            $this->assertSame($name, $templates[$code]['name']);
            $this->assertCount(8, $templates[$code]['loot']);
            foreach ($templates[$code]['loot'] as $item) {
                $this->assertStringStartsWith($name.'の', $item['name']);
            }
        }

        // 旧環境を再現し、初期値だけが新規環境と同じ内容になることを確認する。
        $migration = require database_path('migrations/2026_12_17_010000_rename_initial_boss_materials.php');
        // 直前の妖怪への変更も戻して、初期マスタから順番に更新した場合を再現する。
        $yokai = require database_path('migrations/2026_12_20_070000_rename_yokai_bosses.php');
        $yokai->down();
        $migration->down();
        $this->assertDatabaseHas('items', ['code' => 'boss_tomori_0', 'name' => 'トモリの吸盤']);
        DB::table('items')->where('code', 'boss_yuki_0')->update(['name' => '特別な綿毛']);
        DB::table('items')->where('code', 'boss_shio_7')->update(['description' => '特別な説明']);
        $migration->up();
        $yokai->up();
        $templates['yuki']['loot'][0]['name'] = '特別な綿毛';
        $this->assertSame($templates, Catalog::templates());
        $this->assertDatabaseHas('items', ['code' => 'boss_yuki_0', 'description' => '烏天狗との戦いで得られる素材。']);
        $this->assertDatabaseHas('items', ['code' => 'boss_shio_7', 'description' => '特別な説明']);
    }

    public function test_admin_templates_schedule_and_previews(): void
    {
        config(['settings.username' => 'staff', 'settings.password' => 'test-only']);
        $this->withoutVite();
        $this->get('/settings/bosses')->assertUnauthorized();
        $this->get('/settings/bosses/form')->assertUnauthorized();
        $this->getJson('/settings/bosses/cells?q=home')->assertUnauthorized();
        $this->postJson('/settings/bosses/templates')->assertUnauthorized();
        $this->postJson('/settings/bosses')->assertUnauthorized();
        $this->withBasicAuth('staff', 'test-only');
        $this->get('/settings/bosses')->assertOk()->assertSeeText('開催一覧')->assertSeeText('追加')
            ->assertDontSee('name="hex"', false);
        // 管理画面もゲームと同じ対応表で、旧コードから新しいボスの立ち絵を選ぶ。
        $assets = json_decode(file_get_contents(resource_path('boss-assets.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach (Catalog::templates() as $code => $template) {
            $this->get('/settings/bosses/form?code='.$code)->assertOk()->assertSee($template['name'])
                ->assertSee($assets[$code].'.webp')
                ->assertSee('<select name="code"', false)->assertDontSee('name="name"', false)
                ->assertSeeText(array_column($template['loot'], 'name'))
                ->assertDontSee('name="names[', false);
        }
        $rules = Catalog::templates()['tomori'];
        $params = $rules + ['hex' => 'away', 'start' => '2026-12-06T19:00', 'day' => '2026-12-06', 'hour' => 21, 'period' => 30, 'lead' => 3, 'scale' => 120];
        unset($params['loot']);
        // 旧フォームの素材名が届いても、全員の倉庫や新しい開催に反映させない。
        $this->post('/settings/bosses', ['names' => array_fill(0, 8, '別の名前')] + $params)->assertSessionHasErrors('names');
        $this->assertDatabaseCount('boss_events', 0);
        $this->assertSame($rules['loot'], Catalog::templates()['tomori']['loot']);
        $params['rates'][0] = [60, 30, 10, 0];
        $this->post('/settings/bosses', ['hour' => 24] + $params)->assertSessionHasErrors('hour');
        $this->post('/settings/bosses', ['rates' => array_fill(0, 3, [50, 50, 1, 0])] + $params)->assertSessionHasErrors('rates');
        $this->post('/settings/bosses', $params)->assertRedirect();
        $this->post('/settings/bosses', $params)->assertSessionHasErrors('hex');
        $e = BossEvent::sole();
        $this->assertSame($rules['loot'], $e->rules['loot']);
        $this->assertSame($params['rates'], $e->rules['rates']);
        $this->get('/settings/bosses/form?copy='.$e->id)->assertOk()
            ->assertSeeText(array_column($rules['loot'], 'name'))->assertDontSee('name="names[', false);
        $this->assertSame(54, $e->rules['counter']);
        $this->assertSame($this->start + 10800, $e->ends_at);
        $pin = $this->discover()[0];
        $this->assertTrue($pin['preview']);
        $this->withHeader('X-Boss-Ticket', $pin['ticket'])->postJson(self::URL.$e->id.'/sorties', ['character' => 1, 'reference' => Str::uuid()->toString()])->assertStatus(409);
    }

    public function test_custom_drop_groups_keep_order_and_master_data_on_template_and_copy(): void
    {
        config(['settings.username' => 'staff', 'settings.password' => 'test-only']);
        $this->withoutVite()->withBasicAuth('staff', 'test-only');
        // レア4品とエピック4品を交互に設定。別表の1品は同一品でもよい。
        $ids = [];
        foreach (Catalog::templates() as $boss) {
            $ids[] = $boss['loot'][1]['id'];
            $ids[] = $boss['loot'][3]['id'];
        }
        $groups = [$ids, [$ids[0]]];
        $rates = [[0.1, 10, 10, 20, 20, 20, 19.9, 0], array_fill(0, 8, 12.5), [100]];
        $params = ['template_name' => '混合', 'hex' => 'away', 'start' => '2026-12-06T19:00',
            'day' => '2026-12-06', 'hour' => 21, 'period' => 30, 'lead' => 3, 'scale' => 100,
            'drop_ids' => $groups, 'rates' => $rates, 'loot' => [['name' => '偽の名前']]] + Catalog::templates()['tomori'];
        $url = '/settings/bosses';
        $id = $this->postJson($url.'/templates', $params)->assertCreated()->json('id');
        $saved = json_decode(DB::table('boss_templates')->find($id)->settings, true);
        $this->assertSame($groups, $saved['drop_ids']);
        $this->assertArrayNotHasKey('loot', $saved);
        $this->postJson($url, $params)->assertCreated();
        $event = BossEvent::sole();
        $this->assertSame($groups, RewardRates::dropIds($event->rules));
        $this->assertSame($rates, $event->rules['rates']);
        $this->assertSame('衣蛸の夜光墨', $event->rules['loot'][0]['name']);
        $adjusted = RewardRates::forParticipant($event->rules, 30);
        $this->assertSame(array_map('floatval', $rates[0]), TerrainDropBonus::percentages($adjusted[0]));
        foreach (['code=tomori&template='.$id, 'copy='.$event->id] as $query) {
            $this->get($url.'/form?'.$query)->assertOk()
                ->assertSeeTextInOrder(['参加貢献ドロップ', '衣蛸の夜光墨', '討伐ドロップ', '衣蛸の夜光墨'])
                ->assertSee('name="rates[1][7]" value="12.5"', false)
                ->assertSee('name="rates[2][0]" value="100"', false)
                ->assertDontSee('name="rates[2][1]"', false);
        }
        // 旧テンプレートにはIDがないため、そのボスの標準品目を引き続き使う。
        unset($saved['drop_ids']);
        $default = Catalog::templates()['tomori'];
        $saved['rates'] = $default['rates'];
        DB::table('boss_templates')->where('id', $id)->update(['settings' => json_encode($saved)]);
        $this->get($url.'/form?code=tomori&template='.$id)->assertOk()
            ->assertViewHas('values', fn ($values) => $values['drop_ids'] === RewardRates::dropIds($default));
    }

    public function test_custom_drops_reject_mismatched_missing_and_duplicate_items(): void
    {
        config(['settings.username' => 'staff', 'settings.password' => 'test-only']);
        $this->withBasicAuth('staff', 'test-only');
        $boss = Catalog::templates()['tomori'];
        $id = $boss['loot'][0]['id'];
        $params = ['template_name' => '不正', 'hex' => 'home', 'start' => '2026-12-06T19:00',
            'day' => '2026-12-06', 'hour' => 21, 'period' => 30, 'lead' => 3, 'scale' => 100,
            'rates' => [[100], [100], [100]]] + $boss;
        foreach (['/settings/bosses', '/settings/bosses/templates'] as $url) {
            foreach ([
                ['drop_ids' => [[$id], []]],
                ['drop_ids' => [[$id], [999999999]]],
                ['drop_ids' => [[$id, (string) $id], [$id]], 'rates' => [[50, 50], [50, 50], [100]]],
                ['drop_ids' => [[$id], [$id]], 'rates' => [[100], [20, 80], [100]]],
                ['drop_ids' => [[$id], [$id]], 'rates' => [[100], [100], [99.9]]],
                [], // IDを省略して標準4品に1品分の割合だけを送る場合も拒否。
            ] as $bad) {
                $this->postJson($url, $bad + $params)->assertUnprocessable();
            }
        }
        $this->assertDatabaseCount('boss_events', 0);
        $this->assertDatabaseCount('boss_templates', 0);
    }

    public function test_variable_drop_tables_are_used_for_display_and_warehouse_payout(): void
    {
        config(['settings.username' => 'staff', 'settings.password' => 'test-only']);
        $this->withBasicAuth('staff', 'test-only');
        $rice = DB::table('items')->where('code', 'rice')->value('id');
        $boss = Catalog::templates()['shio'];
        $special = $boss['loot'][2]['id'];
        $spirit = $boss['loot'][6]['id'];
        // 参加は米、貢献はSR、討伐は2行目の霊的素材に固定し、表の境界と付与数を確かめる。
        $params = ['hex' => 'home', 'start' => '2026-12-06T18:00', 'day' => '2026-12-06', 'hour' => 19,
            'period' => 15, 'lead' => 0, 'scale' => 100, 'hp' => 1, 'drop_ids' => [[$rice, $special], [$rice, $spirit]],
            'rates' => [[100, 0], [0, 100], [0, 100]]] + $boss;
        $id = $this->postJson('/settings/bosses', $params)->assertCreated()->json('id');
        $url = self::URL.$id;
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        $this->getJson($url)->assertOk()->assertJsonPath('event.rules.loot.0.category', 'harvest')
            ->assertJsonPath('event.rules.rates', $params['rates']);
        $this->postJson($url.'/sorties', ['character' => 1, 'reference' => (string) Str::uuid()])->assertOk();
        $this->step(3700);
        $this->step(3800);
        $this->getJson($url)->assertOk()->assertJsonCount(7, 'rewards')
            ->assertJsonPath('rewards.0.id', $rice)->assertJsonPath('rewards.1.id', $special)
            ->assertJsonPath('rewards.6.id', $spirit);
        foreach ([$rice => 1, $special => 5, $spirit => 1] as $item => $quantity) {
            $this->assertDatabaseHas('user_items', ['user_id' => 1, 'item_id' => $item, 'quantity' => $quantity]);
        }
    }

    public function test_terrain_bonus_preserves_ratios_across_multiple_normals_and_epics(): void
    {
        // ノーマルが先頭以外に2品。貢献はノーマルを使い切り、討伐はノーマルのみ。
        $rules = ['rates' => [[10, 20, 30, 40], [49, 1, 49, 1], [100]],
            'loot' => array_map(fn ($rarity) => compact('rarity'), ['epic', 'normal', 'epic', 'normal', 'normal'])];
        $adjusted = RewardRates::forParticipant($rules, 15);
        $this->assertEquals([[11.5, 18, 34.5, 36], [50, 0, 50, 0], [100]], array_map(TerrainDropBonus::percentages(...), $adjusted));
    }

    public function test_reward_rates_keep_tenths_on_registration_copy_and_display(): void
    {
        config(['settings.username' => 'staff', 'settings.password' => 'test-only']);
        $this->withoutVite();
        $this->withBasicAuth('staff', 'test-only');
        $params = Catalog::templates()['tomori'] + ['hex' => 'away', 'start' => '2026-12-06T19:00',
            'day' => '2026-12-06', 'hour' => 21, 'period' => 30, 'lead' => 3, 'scale' => 100];
        unset($params['loot']);
        // フォームから来る文字列で検証。合計が100%でも0.01%刻みや範囲外は拒否する。
        $params['rates'] = [['69.9', '20', '10', '0.1'], ['49.8', '30.2', '20.0', '0'], ['0.1', '0.2', '0.3', '99.4']];
        foreach ([['70.01', '29.99', '0', '0'], ['100.1', '-0.1', '0', '0']] as $invalid) {
            $bad = $params;
            $bad['rates'][1] = $invalid;
            $this->post('/settings/bosses', $bad)->assertSessionHasErrors('rates.1.0');
        }
        foreach (['99.3', '99.5'] as $last) {
            $bad = $params;
            $bad['rates'][2][3] = $last;
            $this->post('/settings/bosses', $bad)->assertSessionHasErrors('rates');
        }
        $this->assertDatabaseCount('boss_events', 0);
        $this->post('/settings/bosses', $params)->assertSessionHasNoErrors();
        $e = BossEvent::sole();
        $rates = [[69.9, 20, 10, 0.1], [49.8, 30.2, 20, 0], [0.1, 0.2, 0.3, 99.4]];
        $this->assertSame($rates, $e->rules['rates']);
        $copy = $this->get('/settings/bosses/form?copy='.$e->id)->assertOk()
            ->assertSee('name="rates[0][3]" value="0.1"', false);
        $this->assertSame(12, substr_count($copy->getContent(), 'step="0.1"'));
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket'])
            ->getJson(self::URL.$e->id)->assertOk()->assertJsonPath('event.rules.rates', $rates);
    }

    public function test_boss_map_suggests_the_terrain_but_requires_an_explicit_registered_cell(): void
    {
        config(['settings.username' => 'staff', 'settings.password' => 'test-only']);
        $this->withoutVite()->withBasicAuth('staff', 'test-only');
        // 地形だけを手掛かりに海のマスを選択できる。地図の初期位置は未選択のまま。
        DB::table('terrains')->insert(['code' => 'deep', 'name' => '深海']);
        DB::table('villages')->where('hex_id', 'away')->update(['name' => '', 'terrain_code' => 'deep']);
        $this->get('/settings/bosses/form?code=')->assertOk()->assertSee('地図から選択')
            ->assertSee('type="hidden" name="hex" value=""', false)
            ->assertViewHas('center', fn ($cell) => $cell->hex_id === 'away');
        foreach (['所属村' => 'home', '深海' => 'away', 'awa' => 'away'] as $q => $hex) {
            $this->getJson('/settings/bosses/cells?q='.urlencode($q))->assertOk()
                ->assertJsonCount(1)->assertJsonPath('0.hex_id', $hex)
                ->assertJsonStructure([['hex_id', 'terrain_name', 'name', 'latitude', 'longitude']]);
        }
        $this->getJson('/settings/bosses/cells?q=%25')->assertExactJson([]);
        $this->getJson('/settings/bosses/cells')->assertUnprocessable();
        $params = ['template_name' => '海のマス', 'hex' => 'away', 'period' => 30, 'scale' => 100, 'lead' => 0]
            + Catalog::templates()['tomori'];
        $id = $this->postJson('/settings/bosses/templates', $params)->assertCreated()->json('id');
        $this->get('/settings/bosses/form?code=tomori&template='.$id)->assertOk()
            ->assertSee('name="hex" value="away"', false)->assertSee('id="cell-name">深海', false);
        $this->postJson('/settings/bosses', ['hex' => 'fake', 'day' => '2026-12-06', 'hour' => 21,
            'start' => '2026-12-06T19:00'] + $params)->assertJsonValidationErrors('hex');
        $this->assertDatabaseCount('boss_events', 0);
    }

    public function test_admin_templates_are_named_per_boss_and_never_schedule_an_event(): void
    {
        config(['settings.username' => 'staff', 'settings.password' => 'test-only']);
        $this->withoutVite()->withBasicAuth('staff', 'test-only');
        $url = '/settings/bosses/templates';
        // 場所・日時の未定、別ボスで同名、同ボスでの名前重複を区別する。
        $params = ['template_name' => '週末向け', 'hp' => 7500, 'period' => 15, 'lead' => 24, 'scale' => 105,
            'name' => '任意の名前', 'loot' => [['name' => '任意の素材']]] + Catalog::templates()['tomori'];
        $params['rates'][0] = ['69.9', '20', '10', '0.1'];
        $id = $this->postJson($url, $params)->assertCreated()->assertJsonPath('name', '週末向け')->json('id');
        $this->postJson($url, ['hp' => 5] + $params)->assertUnprocessable()->assertJsonValidationErrors('template_name');
        $this->postJson($url, ['code' => 'shio'] + $params)->assertCreated();
        $this->postJson($url, ['template_name' => '上級者用', 'hex' => 'away', 'start' => '2026-12-06T19:30',
            'day' => '2026-12-07', 'hour' => 0] + $params)->assertCreated();
        foreach (['template_name' => '  ', 'code' => 'other', 'hp' => 0, 'hex' => 'unknown',
            'rates' => array_fill(0, 3, [30, 30, 30, 9.9])] as $field => $bad) {
            $this->postJson($url, [$field => $bad] + $params)->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->assertDatabaseCount('boss_templates', 3);
        $saved = json_decode(DB::table('boss_templates')->find($id)->settings, true);
        $this->assertArrayNotHasKey('name', $saved);
        $this->assertArrayNotHasKey('loot', $saved);
        $this->get('/settings/bosses/form?code=tomori&template='.$id)->assertOk()->assertSeeText(['週末向け', '上級者用'])
            ->assertSee('name="hp" value="7500"', false)->assertSee('name="rates[0][3]" value="0.1"', false)
            ->assertSeeText('衣蛸の吸盤')->assertDontSeeText('任意の素材');
        $this->get('/settings/bosses/form?code=shio')->assertOk()->assertDontSeeText('上級者用');
        $this->get('/settings/bosses/form?code=shio&template='.$id)->assertNotFound();
        $this->postJson('/settings/bosses', $params)->assertUnprocessable()->assertJsonValidationErrors(['hex', 'start', 'day', 'hour']);
        $this->assertDatabaseCount('boss_events', 0);
    }

    public function test_admin_copy_restores_the_initial_setup_and_requires_separate_registration(): void
    {
        config(['settings.username' => 'staff', 'settings.password' => 'test-only']);
        $this->withoutVite()->withBasicAuth('staff', 'test-only');
        $params = ['name' => '別名', 'hex' => 'away', 'start' => '2026-12-06T19:30', 'day' => '2026-12-07',
            'hour' => 0, 'period' => 60, 'lead' => 3, 'scale' => 120] + Catalog::templates()['tomori'];
        $id = $this->postJson('/settings/bosses', $params)->assertCreated()->json('id');
        $source = BossEvent::findOrFail($id);
        $this->assertSame('衣蛸', $source->rules['name']);
        // 戦闘後のHPや倍率適用済みの反撃は、次の開催の基礎値に使わない。
        $source->update(['hp' => 35]);
        $this->get('/settings/bosses/form?copy='.$id)->assertOk()->assertSeeText('複製（未登録）')
            ->assertSee('value="away"', false)->assertSee('value="2026-12-06T19:30"', false)
            ->assertSee('value="2026-12-07"', false)->assertSee('value="0" selected>0時', false)
            ->assertSee('value="60" selected>60分ごと', false)->assertSee('value="3" selected>3時間前', false)
            ->assertSee('name="hp" value="6000"', false)->assertSee('name="counter" value="45"', false)
            ->assertSee('name="scale" value="120"', false);
        $this->postJson('/settings/bosses', $params)->assertJsonValidationErrors('hex');
        $this->postJson('/settings/bosses', ['start' => '2026-12-05T18:00'] + $params)->assertJsonValidationErrors('start');
        $this->assertDatabaseCount('boss_events', 1);
        $this->postJson('/settings/bosses', ['hex' => 'home'] + $params)->assertCreated();
        $this->assertDatabaseCount('boss_events', 2);
        $this->assertSame(35, $source->fresh()->hp);
    }

    public function test_admin_list_filters_by_state_boss_cell_and_japanese_start_date(): void
    {
        config(['settings.username' => 'staff', 'settings.password' => 'test-only']);
        $this->withoutVite()->withBasicAuth('staff', 'test-only');
        $url = '/settings/bosses?';
        $active = $this->spawn();
        $won = $this->spawn(0);
        $won->update(['ended_at' => $this->start, 'next_at' => null]);
        $this->spawn()->update(['ended_at' => $this->start, 'next_at' => null]);
        $this->spawn()->update(['ends_at' => $this->start]);
        $this->spawn()->update(['starts_at' => $this->start + 60]);
        $scheduled = $this->spawn(village: 2);
        // 今は日本時間18時。日付の境界ちょうどから翌日のフィルターに含める。
        $scheduled->update(['visible_at' => $this->start + 60, 'starts_at' => $this->start + 21600,
            'ends_at' => $this->start + 28800, 'rules' => Catalog::templates()['gonta']]);
        foreach (['scheduled', 'preview', 'active', 'settling', 'won', 'timeout'] as $status) {
            $this->get($url.'status='.$status)->assertOk()
                ->assertViewHas('events', fn ($events) => $events->total() === 1 && $events->first()->event_state === $status);
        }
        $this->get($url.'q=away&code=gonta&from=2026-12-07&to=2026-12-07')->assertOk()
            ->assertSee('data-copy="'.$scheduled->id.'"', false)->assertDontSee('data-copy="'.$active->id.'"', false);
        $this->get($url.'to=2026-12-06')->assertOk()->assertViewHas('events', fn ($events) => $events->total() === 5);
        $this->get($url.'q=所属村&code=gonta')->assertOk()->assertSeeText('条件に合う開催はありません。');
    }

    public function test_reward_rolls_match_the_exact_weight_of_each_grade(): void
    {
        // 全出目を数えて0%・0.1%・100%・従来の整数設定を乱数に依存せず検証する。
        foreach ([
            [[69.9, 20, 10, 0.1], [699, 200, 100, 1]],
            [[0.1, 0, 99.8, 0.1], [1, 0, 998, 1]],
            [[0, 0, 100, 0], [0, 0, 1000, 0]],
            [[76, 20, 4, 0], [760, 200, 40, 0]],
        ] as [$rates, $expected]) {
            $weights = RewardRates::weights($rates);
            $counts = [0, 0, 0, 0];
            for ($roll = 1; $roll <= RewardRates::TOTAL; $roll++) {
                $counts[RewardRates::indexForRoll($weights, $roll)]++;
            }
            $this->assertSame($expected, $counts);
        }
    }

    public function test_early_return_and_reentry_paid_once_and_room_separate(): void
    {
        $e = $this->spawn(80);
        $url = self::URL.$e->id;
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        $this->postJson($url.'/sorties', ['character' => 1, 'reference' => Str::uuid()->toString()])->assertOk();
        $this->step(900);
        $change = ['action' => 'return', 'revision' => 1, 'next' => $this->start + 1800];
        $this->actingAs(User::find(2));
        $this->patchJson($url.'/sorties/1', $change)->assertNotFound();
        $this->getJson($url)->assertForbidden();
        $this->actingAs(User::find(1))->patchJson($url.'/sorties/1', $change)->assertOk();
        $this->step(950);
        $this->assertDatabaseCount('character_exp_awards', 1);
        $this->postJson($url.'/sorties', ['character' => 1, 'reference' => Str::uuid()->toString()])->assertOk();
        $this->step(3700);
        $this->getJson($url)->assertOk()->assertJsonCount(7, 'rewards');
        $this->getJson($url.'/ranking')->assertOk()->assertJsonPath('0.damage', 80)->assertJsonPath('0.count', 1);
        $this->getJson($url.'/ranking?village=1')->assertOk()->assertJsonPath('0.damage', 80);
        $this->getJson(self::URL.'history')->assertOk()->assertJsonCount(1);
        $this->assertDatabaseCount('character_exp_awards', 3);
        $this->assertDatabaseCount('boss_payouts', 1);
        $new = $this->spawn(250, 10, 900);
        $this->getJson(self::URL.$new->id.'/chat')->assertForbidden();
    }

    public function test_500_active_battles_50_fairies_each_and_fixed_query_count(): void
    {
        // 一斉に定刻を迎えた場合の計算を検証。配布や帰着を含まない戦闘1回分。
        $e = $this->spawn(100000, 1);
        $row = $e->getAttributes();
        unset($row['id']);
        DB::table('boss_events')->insert(array_fill(0, 499, $row));
        $rows = [];
        for ($i = 2; $i <= 50; $i++) {
            $rows[] = ['user_id' => 1, 'village_id' => 1, 'id' => $i];
        }
        DB::table('characters')->insert($rows);
        $stats = json_encode(['hit' => 25, 'taken' => 1, 'back' => 10, 'items' => []]);
        for ($id = 1; $id <= 500; $id++) {
            $rows = [];
            for ($n = 1; $n <= 50; $n++) {
                $rows[] = ['event_id' => $id, 'user_id' => 1, 'character_id' => $n, 'stats' => $stats, 'sent_at' => $this->start, 'reference' => Str::uuid()->toString(),
                    'arrives_at' => $this->start + 50, 'hp' => 100, 'hit_limit' => 8];
            }
            DB::table('boss_sorties')->insert($rows);
        }
        $at = $this->start + 900;
        $battle = app(Battle::class);
        $started = hrtime(true);
        DB::enableQueryLog();
        $battle->tick(1, $at);
        $this->assertLessThanOrEqual(7, count(DB::getQueryLog()));
        DB::disableQueryLog();
        for ($i = 2; $i <= 500; $i++) {
            $battle->tick($i, $at);
        }
        if (getenv('BOSS_BENCHMARK')) {
            fwrite(STDERR, '500 battles (ms) '.round((hrtime(true) - $started) / 1e6).PHP_EOL);
        }
        $this->assertSame(500, BossEvent::where('hp', 90000)->count());
        $this->assertSame(25000, BossSortie::where('hp', 92)->where('damage', 200)->count());
        $this->assertDatabaseCount('boss_rounds', 500);
    }

    // 待機中の直接回復・行動の締切・持ち込み重複・HP半分の境界。
    public function test_field_heal_and_repeated_effect_guard(): void
    {
        $e = $this->spawn(300, 49);
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        $url = self::URL.$e->id.'/sorties';
        $data = ['character' => 1, 'reference' => Str::uuid()->toString()];
        $ids = DB::table('items')->whereIn('code', ['boss_heal_50', 'boss_wing_1', 'boss_wing_2'])->pluck('id', 'code');
        foreach ($ids as $id) {
            DB::table('user_items')->insert(['item_id' => $id, 'user_id' => 1, 'quantity' => 2]);
        }
        $this->postJson($url, $data + ['supplies' => ['boss_wing_1', 'boss_wing_2']])->assertStatus(409);
        $this->postJson($url, $data + ['supplies' => ['boss_heal_50']])->assertStatus(409);
        DB::table('characters')->where('id', 1)->update(['hp_units' => 4900]);
        $this->postJson($url, $data)->assertStatus(409);
        DB::table('characters')->where('id', 1)->update(['hp_units' => 5000]);
        $this->postJson($url, $data)->assertOk();
        $this->step(900);
        $this->assertSame(1, BossSortie::sole()->hp);
        $this->step(1700);
        $this->assertSame(1, BossSortie::sole()->hp);
        $heal = ['action' => 'heal', 'code' => 'boss_heal_50', 'next' => $this->start + 1800, 'revision' => 1];
        $this->patchJson($url.'/1', $heal)->assertOk();
        $this->patchJson($url.'/1', $heal)->assertStatus(409);
        $this->assertDatabaseHas('user_items', ['item_id' => $ids['boss_heal_50'], 'quantity' => 1]);
        $this->step(1800);
        $this->assertSame(2, BossSortie::sole()->hp);
    }

    public function test_failed_reward_transaction_restarts_without_a_second_grant(): void
    {
        $e = $this->spawn(10);
        $this->withHeader('X-Boss-Ticket', $this->discover()[0]['ticket']);
        $this->postJson(self::URL.$e->id.'/sorties', ['character' => 1, 'reference' => Str::uuid()->toString()])->assertOk();
        $this->travelTo(now()->addSeconds(905));
        app(Battle::class)->tick($e->id, now()->timestamp);
        $id = DB::table('boss_payouts')->value('id');
        // 報酬をすべて記帳した直後にロールバックし、次回の時計で再処理させる。
        DB::beginTransaction();
        app(Settlement::class)->pay($id);
        DB::rollBack();
        $this->assertDatabaseCount('user_items', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('character_exp_awards', 0);
        $this->step(1000);
        $this->step(1001);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('character_exp_awards', 2);
        $this->assertSame(7, (int) DB::table('user_items')->sum('quantity'));
    }

    // 500開催でも地図応答は画面内の1件だけ。全て同時刻に期限到来させる。
    public function test_500_independent_timers_and_bounded_map(): void
    {
        $e = $this->spawn(100, 10, 900);
        DB::table('villages')->where('id', 2)->update(['longitude' => 136]);
        $row = $e->getAttributes();
        unset($row['id']);
        $row['village_id'] = 2;
        DB::table('boss_events')->insert(array_fill(0, 499, $row));
        $this->assertCount(1, $this->discover());
        // 同時に500開催でも全地域の概要と人数をまとめて読み、個体ごとのSQLを発行しない。
        DB::enableQueryLog();
        $this->getJson(self::URL.'active')->assertOk()->assertJsonCount(500, 'events');
        $this->assertCount(1, array_filter(DB::getQueryLog(), fn ($query) => str_contains($query['query'], 'boss_sorties')));
        DB::disableQueryLog();
        $this->step(900);
        $this->getJson(self::URL.'active')->assertOk()->assertJsonPath('events', []);
        $this->assertSame(500, BossEvent::whereNotNull('ended_at')->count());
        foreach ([1, 3, 7, 15, 25] as $i => $cut) {
            $this->assertSame($i, Battle::draws($cut * 100 - 1, 10000));
            $this->assertSame($i + 1, Battle::draws($cut * 100, 10000));
        }
    }
}

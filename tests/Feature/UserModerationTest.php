<?php

namespace Tests\Feature;

use App\Events\ChatMessage;
use App\Models\User;
use App\Models\UserReport;
use App\Services\PlazaChat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class UserModerationTest extends TestCase
{
    private User $viewer;
    private User $author;
    private string $mute;
    private string $report;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->freezeSecond();
        Event::fake([ChatMessage::class]);
        Mail::fake();

        // ミュート・通報の制約と通知用カラムは本体の migration で検証する。
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, text_id TEXT, village_id INTEGER,
            avatar TEXT, email TEXT, email_verified_at TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        // 交流広場での履歴・通報・個人チャンネル配信では、所属と駐屯を区別する。
        DB::statement('CREATE TABLE villages (id INTEGER PRIMARY KEY, hex_id TEXT UNIQUE, name TEXT, center_village_id INTEGER, disbands_at TEXT)');
        DB::statement('CREATE TABLE characters (id INTEGER PRIMARY KEY, user_id INTEGER, village_id INTEGER, specialty INTEGER,
            destination_village_id INTEGER, station_lost INTEGER DEFAULT 0, boss_sortie_id INTEGER, harvest_expedition_id INTEGER, stationed_at TEXT)');
        DB::statement('CREATE TABLE chat_messages (id INTEGER PRIMARY KEY, type INTEGER, user_id INTEGER,
            sender_user_text_id TEXT, recipient_user_id INTEGER, recipient_user_text_id TEXT, target_id INTEGER,
            message TEXT, origin_h3 TEXT, ip_address TEXT, user_agent TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        (require database_path('migrations/2026_10_13_233548_create_notifications_table.php'))->up();
        (require database_path('migrations/2026_11_01_130600_create_chat_bans_table.php'))->up();
        (require database_path('migrations/2026_12_07_010000_create_user_follows.php'))->up();
        (require database_path('migrations/2026_12_07_040000_add_world_notification_settings.php'))->up();
        (require database_path('migrations/2026_12_18_010000_create_user_moderation_tables.php'))->up();
        (require database_path('migrations/2026_12_19_031000_create_normal_chat_tables.php'))->up();
        // 既読申告でもミュート・現在の駐屯状況・村民資格を検証する。
        (require database_path('migrations/2026_12_27_120000_add_chat_room_state.php'))->up();
        $this->viewer = User::create(['name' => '受信者', 'email' => 'reader@example.test']);
        $this->author = User::create(['name' => '送信者']);
        $this->mute = '/api/world/users/'.$this->author->id.'/mute';
        $this->report = '/api/world/users/'.$this->author->id.'/reports';
    }

    // 同じマスにいる利用者だけを通常の配信候補にする。
    private function nearby(User $user): string
    {
        $token = (string) \Illuminate\Support\Str::uuid();
        app(\App\Services\NormalChat::class)->locate($user, $token, '882e6105edfffff');

        return $token;
    }

    private function sendDirect(User $recipient): int
    {
        return $this->actingAs($this->author)->postJson('/api/chat/send', [
            'type' => 'direct', 'message' => '個人宛の原文',
            'recipient_text_id' => $recipient->text_id, 'recipient_user_id' => $recipient->id,
        ])->assertCreated()->json('message.id');
    }

    public function test_mutes_are_private_idempotent_and_independent_of_follows(): void
    {
        $this->getJson('/api/world/mutes')->assertUnauthorized();
        $this->putJson($this->mute)->assertUnauthorized();
        $this->deleteJson($this->mute)->assertUnauthorized();
        $this->postJson($this->report, ['reason' => 'spam', 'source' => 'profile'])->assertUnauthorized();
        $this->actingAs($this->author)->putJson($this->mute)->assertUnprocessable();
        $follow = ['follower_id' => $this->viewer->id, 'followed_id' => $this->author->id, 'deleted_at' => null];
        DB::table('user_follows')->insert($follow);

        $this->actingAs($this->viewer)->putJson($this->mute)->assertOk();
        $this->putJson($this->mute)->assertOk();
        $this->assertDatabaseCount('user_mutes', 1);
        // 表示名と公開IDが変わっても、同じアカウントをミュートし続ける。
        $this->author->forceFill(['name' => '新しい名前', 'text_id' => 'new-author', 'avatar' => 'new.webp'])->save();
        $this->getJson('/api/world/mutes')->assertOk()->assertExactJson(['users' => [[
            'id' => $this->author->id, 'name' => '新しい名前', 'text_id' => 'new-author',
            'avatar_url' => $this->author->avatar_url,
        ]]]);
        $this->actingAs($this->author)->getJson('/api/world/mutes')->assertOk()->assertJsonPath('users', []);
        $this->actingAs($this->viewer)->deleteJson($this->mute)->assertOk();
        $this->deleteJson($this->mute)->assertOk();
        $this->assertDatabaseCount('user_mutes', 0);
        $this->assertDatabaseHas('user_follows', $follow);
        $this->assertDatabaseCount('notifications', 0);
        Event::assertNotDispatched(ChatMessage::class);
    }

    public function test_muted_direct_messages_skip_unread_receipts_delivery_and_both_mail_checks(): void
    {
        $this->viewer->forceFill(['email_verified_at' => now(), 'notification_preferences' => [
            'email_enabled' => true, 'email_direct' => true,
        ]])->save();
        $before = $this->sendDirect($this->viewer);
        $this->assertNotNull(DB::table('chat_messages')->where('id', $before)->value('mail_due_at'));
        $this->actingAs($this->viewer)->putJson($this->mute)->assertOk();
        $this->assertDatabaseHas('chat_messages', ['id' => $before, 'mail_due_at' => null]);
        $during = $this->sendDirect($this->viewer);
        $this->assertDatabaseHas('chat_messages', ['id' => $during, 'mail_due_at' => null]);
        Event::assertDispatched(ChatMessage::class, fn ($event) => $event->broadcastWith()['id'] === $during
            && array_column($event->broadcastOn(), 'name') === ['private-chat.user.'.$this->author->id]);
        $this->getJson('/api/chat/messages')->assertOk()->assertJsonCount(2, 'messages');
        $this->actingAs($this->viewer)->getJson('/api/chat/messages')->assertOk()
            ->assertJsonPath('messages', [])->assertJsonPath('unread_direct_ids', []);
        // 個人タブで取り直しても、ミュートした人の本文と新着マークを復元しない。
        $this->getJson('/api/chat/messages?filter=direct')->assertOk()
            ->assertJsonPath('messages', [])->assertJsonPath('unread_direct_ids', []);
        $this->putJson('/api/chat/messages/read', ['ids' => [$before, $during]])->assertOk();
        $this->assertSame(0, DB::table('chat_messages')->whereNotNull('recipient_read_at')->count());

        // ミュートと予約の競合で配信予定が残った場合も、送信時に再判定する。
        DB::table('chat_messages')->where('id', $before)->update(['mail_due_at' => now()]);
        $this->artisan('world:send-notification-emails')->assertSuccessful();
        Mail::assertNothingSent();
        $this->assertDatabaseHas('chat_messages', ['id' => $before, 'mail_due_at' => null]);
        $this->deleteJson($this->mute)->assertOk();
        $this->getJson('/api/chat/messages')->assertOk()->assertJsonCount(2, 'messages');
        $this->sendDirect($this->viewer);
        $this->travel(31)->minutes();
        $this->artisan('world:send-notification-emails')->assertSuccessful();
        Mail::assertSentCount(1);
    }

    public function test_direct_history_filters_the_pair_before_limiting_but_keeps_other_unread_messages(): void
    {
        // 最近の相手50件から外れた相手でも、本人との送受信だけを読み直せる。
        $older = $this->sendDirect($this->viewer);
        $other = User::create(['name' => '最近の相手']);
        DB::table('chat_messages')->insert(array_fill(0, 50, [
            'type' => 4, 'user_id' => $other->id, 'recipient_user_id' => $this->viewer->id, 'message' => '新着',
        ]));
        $url = '/api/chat/messages?filter=direct&user_id='.$this->author->id;
        $this->actingAs($this->viewer)->getJson($url)->assertOk()->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.id', $older)->assertJsonCount(50, 'unread_direct_ids')
            ->assertJsonPath('direct_partners', [$other->only(['id', 'name', 'text_id'])]);
        $this->postJson('/api/chat/send', [
            'type' => 'direct', 'recipient_text_id' => $this->author->text_id, 'recipient_user_id' => $this->author->id,
            'message' => '返事',
        ])->assertCreated();
        $this->getJson($url)->assertJsonCount(2, 'messages')->assertJsonPath('direct_partners.0.id', $this->author->id)
            ->assertJsonPath('direct_partners.1.id', $other->id);
        // ミュート後も自分の送信控えは残すが、相手一覧への再掲はしない。
        $this->putJson($this->mute)->assertOk();
        $this->getJson($url)->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.message', '返事')
            ->assertJsonCount(1, 'direct_partners')->assertJsonPath('direct_partners.0.id', $other->id);
        // 別の会話を非表示にしても、ミュートした相手への送信控えは残す。
        $this->getJson('/api/chat/messages?filter=all&hidden=direct:'.$other->id)->assertOk()
            ->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.message', '返事')
            ->assertJsonCount(49, 'unread_direct_ids')->assertJsonPath('direct_partners.0.id', $other->id);
    }

    public function test_hidden_rooms_are_excluded_before_limits_without_changing_direct_unread_or_room_access(): void
    {
        $this->preparePlaza();
        $this->actingAs($this->viewer);
        $url = '/api/chat/messages?filter=all&hidden=';
        $hidden = 'global,normal,plaza:20,direct:'.$this->author->id;
        // 最新50件がすべて非表示でも、その前の村と別の広場の発言までさかのぼる。
        $line = ['user_id' => $this->viewer->id, 'target_id' => 10];
        DB::table('chat_messages')->insert([['type' => 2, 'message' => '所属村'] + $line, ['type' => 9, 'message' => '交流'] + $line]);
        foreach ([['type' => 3], ['type' => 9, 'target_id' => 20], ['type' => 4, 'recipient_user_id' => $this->viewer->id]] as $target) {
            DB::table('chat_messages')->insert(array_fill(0, 50, $target + ['user_id' => $this->author->id, 'message' => '新着']));
        }
        $this->getJson($url.$hidden)->assertOk()->assertJsonCount(2, 'messages')->assertJsonPath('messages.0.message', '所属村')
            ->assertJsonPath('messages.1.message', '交流')->assertJsonCount(50, 'unread_direct_ids')
            ->assertJsonPath('direct_partners.0.id', $this->author->id);
        $this->getJson($url.$hidden.',village')->assertOk()->assertJsonCount(1, 'messages');
        $this->getJson('/api/chat/messages?filter=plaza&village_id=20&hidden='.$hidden)->assertOk()->assertJsonCount(50, 'messages');
        $this->getJson($url.'plaza:0')->assertUnprocessable()->assertJsonValidationErrors('hidden');
        // 保存設定と同じく200件までは受け付け、重複を含む過剰な指定も上限で拒否する。
        $this->getJson($url.str_repeat('global,', 199).'village')->assertOk();
        $this->getJson($url.str_repeat('global,', 200).'village')->assertUnprocessable()->assertJsonValidationErrors('hidden');
    }

    private function preparePlaza(): void
    {
        // 10は受信者の所属村。発言者の所属村20の中心と周囲21に、受信者の妖精を1体ずつ置く。
        DB::table('villages')->insert([
            ['id' => 10, 'center_village_id' => 10, 'name' => '花村'],
            ['id' => 20, 'center_village_id' => 20, 'name' => '月村'],
            ['id' => 21, 'center_village_id' => 20, 'name' => null],
            ['id' => 30, 'center_village_id' => null, 'name' => null],
        ]);
        $this->viewer->forceFill(['village_id' => 10])->save();
        $this->author->forceFill(['village_id' => 20])->save();
        foreach ([20, 21] as $cell) {
            DB::table('characters')->insert(['user_id' => $this->viewer->id, 'village_id' => $cell, 'specialty' => 1, 'stationed_at' => now()]);
        }
    }

    public function test_plaza_is_distinct_from_private_village_chat_and_legacy_prefecture_history(): void
    {
        $this->preparePlaza();
        $this->assertSame([
            ['village_id' => 10, 'name' => '花村', 'stationed_count' => 0, 'is_home' => true],
            ['village_id' => 20, 'name' => '月村', 'stationed_count' => 2, 'is_home' => false],
        ], PlazaChat::rooms($this->viewer->id));
        $url = '/api/chat/messages?filter=plaza&village_id=20';
        $this->getJson($url)->assertOk()->assertJsonPath('messages', []);
        DB::table('chat_messages')->insert(['type' => 5, 'target_id' => 20, 'user_id' => $this->author->id, 'message' => '旧都道府県']);
        $private = $this->actingAs($this->author)->postJson('/api/chat/send', [
            'type' => 'village', 'village_id' => 20, 'message' => '村民だけ',
        ])->assertCreated()->json('message.id');
        $this->actingAs($this->viewer);
        // 駐屯している他村の村民限定発言は、IDが分かっても既読にできない。
        $this->putJson('/api/chat/rooms/read', ['room' => 'village:20', 'message_id' => $private])->assertForbidden();
        $plaza = ['type' => 'plaza', 'message' => 'お邪魔します'];
        foreach ([[], ['village_id' => 21], ['village_id' => 30], ['village_id' => 99]] as $invalid) {
            $this->postJson('/api/chat/send', $plaza + $invalid)->assertUnprocessable()->assertJsonValidationErrors('village_id');
        }
        $response = $this->postJson('/api/chat/send', $plaza + ['village_id' => 20, 'target_id' => 10])
            ->assertCreated()->assertJsonPath('message.type', 9)->assertJsonPath('message.village_id', 20)
            ->assertJsonPath('message.sender_user_name', $this->viewer->name)->json('message');
        $this->getJson('/api/chat/messages?filter=village&village_id=20')->assertOk()->assertJsonPath('messages', []);
        $this->getJson('/api/chat/messages')->assertOk()->assertJsonPath('messages', [$response]);
        $this->getJson('/api/chat/messages?filter=plaza&village_id=10')->assertOk()->assertJsonPath('messages', []);
        $this->actingAs($this->author)->getJson($url)->assertOk()->assertJsonPath('messages', [$response]);
        // 2体が駐屯しても各所有者の個人チャンネルには1回だけ配信。
        Event::assertDispatched(ChatMessage::class, function ($event) use ($response) {
            if ($event->broadcastWith() !== $response) {
                return false;
            }
            $this->assertEqualsCanonicalizing(['private-chat.user.'.$this->author->id, 'private-chat.user.'.$this->viewer->id],
                array_column($event->broadcastOn(), 'name'));

            return true;
        });
    }

    public function test_plaza_rechecks_the_last_fairy_mutes_bans_and_reports_even_for_queued_messages(): void
    {
        $this->preparePlaza();
        $post = ['type' => 'plaza', 'village_id' => 20, 'message' => 'ようこそ'];
        $id = $this->actingAs($this->author)->postJson('/api/chat/send', $post)->assertCreated()->json('message.id');
        $report = ['message_id' => $id, 'source' => 'chat', 'reason' => 'spam'];
        $url = '/api/chat/messages?filter=plaza&village_id=20';
        DB::table('characters')->where('village_id', 20)->update(['destination_village_id' => 10]);
        $this->actingAs($this->viewer)->getJson($url)->assertJsonCount(1, 'messages');
        $read = ['room' => 'plaza:20', 'message_id' => $id];
        $this->putJson('/api/chat/rooms/read', $read)->assertOk();
        $this->putJson($this->mute)->assertOk();
        $this->putJson('/api/chat/rooms/read', $read)->assertForbidden();
        $this->getJson($url)->assertJsonPath('messages', []);
        $this->postJson($this->report, $report)->assertCreated();
        $onlyResident = fn ($event) => array_column($event->broadcastOn(), 'name') === ['private-chat.user.'.$this->author->id];
        Event::assertDispatched(ChatMessage::class, $onlyResident);
        $this->deleteJson($this->mute)->assertOk();
        DB::table('chat_bans')->insert(['user_id' => $this->viewer->id]);
        $this->postJson('/api/chat/send', $post)->assertUnprocessable()->assertJsonValidationErrors('message');
        DB::table('chat_bans')->where('user_id', $this->viewer->id)->delete();

        // 配信待ちの間に最後の妖精が出発し、他の利用者が新しく入った場合も旧購読先には送らない。
        DB::table('characters')->where('village_id', 21)->update(['boss_sortie_id' => 1]);
        // すでに既読を付けた部屋でも、最後の妖精が出発したら再申告を許さない。
        $this->putJson('/api/chat/rooms/read', $read)->assertForbidden();
        User::create(['name' => '新しい村人'])->forceFill(['village_id' => 20])->save();
        Event::assertDispatched(ChatMessage::class, $onlyResident);
        $this->getJson($url)->assertOk()->assertJsonPath('messages', []);
        $this->getJson('/api/chat/messages')->assertOk()->assertJsonPath('messages', []);
        $this->postJson('/api/chat/send', $post)->assertUnprocessable()->assertJsonValidationErrors('village_id');
        $this->postJson($this->report, $report)->assertUnprocessable()->assertJsonValidationErrors('message_id');
        DB::table('villages')->where('id', 20)->update(['disbands_at' => now()]);
        Event::assertDispatched(ChatMessage::class, fn ($event) => $event->broadcastOn() === []);
        // 同じ中心で再開村しても、旧村の非表示発言はキューから再送しない。
        DB::table('chat_messages')->where('id', $id)->update(['deleted_at' => now()]);
        DB::table('villages')->where('id', 20)->update(['disbands_at' => null]);
        Event::assertDispatched(ChatMessage::class, fn ($event) => $event->broadcastOn() === []);
    }

    public function test_plaza_excludes_invalid_stations_and_owners_but_keeps_harvest_preparation(): void
    {
        $this->preparePlaza();
        $stations = DB::table('characters')->where('user_id', $this->viewer->id);
        $stations->update(['harvest_expedition_id' => 1]);
        $this->assertCount(2, PlazaChat::rooms($this->viewer->id));
        // 待機中から遠征出発、移動、拠点喪失、空き地、未選択枠までどれも新たな資格にはしない。
        foreach ([['stationed_at' => null], ['destination_village_id' => 20], ['station_lost' => 1],
            ['village_id' => 30], ['specialty' => null]] as $state) {
            $stations->update($state + ['stationed_at' => now(), 'destination_village_id' => null,
                'station_lost' => 0, 'village_id' => 20, 'specialty' => 1]);
            $this->assertSame([10], array_column(PlazaChat::rooms($this->viewer->id), 'village_id'));
        }
        $stations->update(['specialty' => 1]);
        $this->viewer->forceFill(['village_id' => 20])->save();
        $this->assertCount(1, PlazaChat::rooms($this->viewer->id));
        $this->assertCount(2, PlazaChat::audience(20));
        $this->viewer->forceFill(['village_id' => null])->save();
        $this->assertSame([], PlazaChat::rooms($this->viewer->id));
        $this->author->delete();
        $this->assertSame([], PlazaChat::audience(20));
    }

    public function test_history_filters_before_limiting_and_only_omits_muters_from_private_channels(): void
    {
        DB::table('villages')->insert(['id' => 10, 'hex_id' => '882e6105edfffff']);
        $other = User::create(['name' => '別の村人']);
        foreach ([$this->viewer, $this->author, $other] as $resident) {
            $resident->forceFill(['village_id' => 10])->save();
        }
        $this->actingAs($this->viewer)->putJson($this->mute)->assertOk();
        $this->actingAs($this->author);
        $this->nearby($this->viewer);
        $this->nearby($other);
        foreach ([['type' => 'village', 'village_id' => 10], ['type' => 'normal', 'location_id' => $this->nearby($this->author)]] as $payload) {
            $id = $this->postJson('/api/chat/send', $payload + ['message' => 'こんにちは'])->assertCreated()->json('message.id');
            Event::assertDispatched(ChatMessage::class, function ($event) use ($id, $other) {
                $names = array_column($event->broadcastOn(), 'name');
                sort($names);

                return $event->broadcastWith()['id'] === $id && $names === [
                    'private-chat.user.'.$this->author->id, 'private-chat.user.'.$other->id,
                ];
            });
        }
        $this->actingAs($other)->getJson('/api/chat/messages')->assertOk()->assertJsonCount(2, 'messages');
        $this->actingAs($this->viewer)->getJson('/api/chat/messages')->assertOk()->assertJsonPath('messages', []);

        // 新しい投稿200件がすべてミュート対象でも、その前の可視行を落とさない。
        DB::table('chat_messages')->insert(['user_id' => $other->id, 'type' => 3, 'message' => '表示対象']);
        DB::table('chat_messages')->insert(array_fill(0, 200, ['user_id' => $this->author->id, 'type' => 3, 'message' => '非表示']));
        $this->getJson('/api/chat/messages')->assertOk()->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.message', '表示対象');
    }

    public function test_profile_reports_validate_the_target_and_do_not_penalize_or_mute_automatically(): void
    {
        $payload = ['source' => 'profile', 'reason' => 'profile', 'details' => '名前について'];
        $this->actingAs($this->author)->postJson($this->report, $payload)->assertUnprocessable();
        $this->actingAs($this->viewer);
        foreach ([['reason' => 'invalid'], ['source' => 'chat'], ['message_id' => 1], ['details' => str_repeat('あ', 1001)]] as $invalid) {
            $this->postJson($this->report, $invalid + $payload)->assertUnprocessable();
        }
        $this->postJson($this->report, $payload)->assertCreated();
        $this->postJson($this->report, $payload)->assertOk();
        $this->assertDatabaseCount('user_reports', 1);
        $this->assertDatabaseHas('user_reports', $payload + [
            'reporter_id' => $this->viewer->id, 'reported_user_id' => $this->author->id,
            'status' => 'pending', 'message_id' => null,
        ]);
        $this->assertDatabaseCount('user_mutes', 0);
        $this->assertDatabaseCount('chat_bans', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_chat_reports_verify_recipient_and_author_without_copying_the_message(): void
    {
        $other = User::create(['name' => '第三者']);
        $id = $this->sendDirect($this->viewer);
        $payload = ['reason' => 'abuse', 'source' => 'chat', 'message_id' => $id];
        $this->actingAs($other)->postJson($this->report, $payload)->assertUnprocessable();
        $this->actingAs($this->viewer)->postJson('/api/world/users/'.$other->id.'/reports', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('user_reports', 0);
        $this->putJson($this->mute)->assertOk();
        // 偽の本文も本物の原文も保存せず、報告者と対応状態はサーバーが決める。
        $this->postJson($this->report, $payload + [
            'evidence' => ['body' => '偽の本文'], 'reporter_id' => $other->id, 'status' => 'resolved',
        ])->assertCreated()->assertExactJson(['ok' => true]);
        $this->postJson($this->report, $payload)->assertOk();
        DB::table('chat_messages')->where('id', $id)->delete();
        $saved = UserReport::sole();
        $this->assertSame($this->viewer->id, $saved->reporter_id);
        $this->assertSame('pending', $saved->status);
        $this->assertSame('chat', $saved->source);
        $this->assertNull($saved->message_id);
        $this->assertNull($saved->evidence);
        $saved->forceFill(['status' => 'resolved'])->save();
        $this->postJson($this->report, $payload)->assertUnprocessable();
    }

    public function test_reports_obey_village_and_normal_visibility_without_storing_coordinates(): void
    {
        // 発言IDを知っていても、他村の村チャットや範囲外の発言は通報できない。
        DB::table('villages')->insert([['id' => 10, 'hex_id' => '882e6105edfffff'], ['id' => 16, 'hex_id' => '882e610465fffff']]);
        $this->author->forceFill(['village_id' => 10])->save();
        $this->actingAs($this->author);
        $ids = [];
        $normal = ['type' => 'normal', 'location_id' => $this->nearby($this->author)];
        foreach ([['type' => 'village', 'village_id' => 10], $normal] as $payload) {
            $ids[] = $this->postJson('/api/chat/send', $payload + ['message' => '対象発言'])->assertCreated()->json('message.id');
        }
        $this->viewer->forceFill(['village_id' => 16])->save();
        $this->actingAs($this->viewer);
        foreach ($ids as $id) {
            $this->postJson($this->report, ['source' => 'chat', 'message_id' => $id, 'reason' => 'abuse'])->assertUnprocessable();
        }
        $this->viewer->forceFill(['village_id' => 10])->save();
        // 後から同じ場所に来ても過去の発言は通報できない。新しい発言だけが対象になる。
        $this->nearby($this->viewer);
        $this->postJson($this->report, ['source' => 'chat', 'message_id' => $ids[1], 'reason' => 'abuse'])->assertUnprocessable();
        $ids[1] = $this->actingAs($this->author)->postJson('/api/chat/send', $normal + ['message' => '新しい発言'])->assertCreated()->json('message.id');
        $this->actingAs($this->viewer);
        // 同じ相手・種類・理由・補足の未対応分は、異なる発言から開いても1件にまとめる。
        foreach ($ids as $index => $id) {
            $this->postJson($this->report, ['source' => 'chat', 'message_id' => $id, 'reason' => 'abuse'])
                ->assertStatus($index === 0 ? 201 : 200);
        }
        $this->assertNull(UserReport::sole()->evidence);
        $this->postJson($this->report, ['source' => 'chat', 'message_id' => $id, 'reason' => 'spam'])->assertCreated();
    }
}

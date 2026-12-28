<?php

namespace Tests\Feature;

use App\Events\ChatMessage as ChatMessageEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ChatDisplayNameTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // テスト用SQLiteに、DMの送受信で使う列だけを用意する。
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, text_id TEXT, village_id INTEGER, avatar TEXT,
            created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        // 「すべて」でも交流広場に今参加できるかを確認する。
        DB::statement('CREATE TABLE villages (id INTEGER PRIMARY KEY, hex_id TEXT UNIQUE, center_village_id INTEGER, disbands_at TEXT)');
        DB::statement('CREATE TABLE characters (id INTEGER PRIMARY KEY, user_id INTEGER, village_id INTEGER, specialty INTEGER,
            destination_village_id INTEGER, station_lost INTEGER, boss_sortie_id INTEGER, harvest_expedition_id INTEGER, stationed_at TEXT)');
        DB::statement('CREATE TABLE chat_bans (user_id INTEGER, expires_at TEXT)');
        DB::statement('CREATE TABLE chat_messages (id INTEGER PRIMARY KEY, type INTEGER, user_id INTEGER,
            sender_user_text_id TEXT, recipient_user_id INTEGER, recipient_user_text_id TEXT, target_id INTEGER,
            message TEXT, origin_h3 TEXT, ip_address TEXT, user_agent TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        // 履歴・配信・個人チャットの通知はいずれも受信者のミュート設定を参照する。
        (require database_path('migrations/2026_12_18_010000_create_user_moderation_tables.php'))->up();
        (require database_path('migrations/2026_12_19_031000_create_normal_chat_tables.php'))->up();
        // 村のメンションとアカウントごとの部屋設定は本番と同じ migration で検証する。
        (require database_path('migrations/2026_12_27_120000_add_chat_room_state.php'))->up();
        Event::fake([ChatMessageEvent::class]);
    }

    private function prepareNotificationMail(): void
    {
        $this->freezeSecond();
        \Illuminate\Support\Facades\Mail::fake();
        DB::statement('ALTER TABLE users ADD COLUMN email TEXT');
        DB::statement('ALTER TABLE users ADD COLUMN email_verified_at TEXT');
        (require database_path('migrations/2026_10_13_233548_create_notifications_table.php'))->up();
        (require database_path('migrations/2026_12_07_040000_add_world_notification_settings.php'))->up();
    }

    public function test_notice_mail_respects_each_category_and_escapes_announcement_text(): void
    {
        $this->prepareNotificationMail();
        Event::fake([\App\Events\WorldNotificationCreated::class]);
        $user = User::create(['name' => '読者', 'email' => 'reader@example.test']);
        $user->forceFill(['email_verified_at' => now(), 'notification_preferences' => [
            'email_enabled' => true, 'email_notices' => true, 'email_follow' => false,
        ]])->save();
        $follower = User::create(['name' => '新しい村人']);
        \App\Models\Notification::recordAnnouncement($user, '運営から <b>お知らせ</b>');
        \App\Models\Notification::recordFollow($user, $follower);
        $this->artisan('world:send-notification-emails')->assertSuccessful();
        \Illuminate\Support\Facades\Mail::assertSentCount(1);
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mails\WorldNotificationMail::class, function ($mail) {
            $mail->assertSeeInHtml('&lt;b&gt;お知らせ&lt;/b&gt;', false);
            return $mail->hasTo('reader@example.test');
        });
        $this->actingAs($user)->patchJson('/api/world/settings/notifications', ['email_follow' => true, 'email_notices' => false])->assertOk();
        \App\Models\Notification::recordFollow($user->fresh(), $follower);
        \App\Models\Notification::recordAnnouncement($user->fresh(), '次のお知らせ');
        $this->artisan('world:send-notification-emails')->assertSuccessful();
        \Illuminate\Support\Facades\Mail::assertSentCount(2);
    }

    public function test_unread_mail_waits_thirty_minutes_and_only_the_recipient_can_cancel_it_by_reading(): void
    {
        $this->prepareNotificationMail();
        $sender = User::create(['name' => '送信者']);
        $recipient = User::create(['name' => '受信者', 'email' => 'recipient@example.test']);
        $settings = '/api/world/settings/notifications';
        $this->actingAs($recipient)->patchJson($settings, ['email_enabled' => true])->assertUnprocessable();
        $recipient->forceFill(['email_verified_at' => now()])->save();
        $this->patchJson($settings, ['email_enabled' => true, 'email_direct' => true])->assertOk();
        $this->patchJson($settings, ['push_enabled' => false])->assertOk()->assertJsonPath('preferences.email_direct', true);
        $send = fn () => $this->actingAs($sender)->postJson('/api/chat/send', [
            'type' => 'direct', 'message' => '個人チャットの本文', 'recipient_text_id' => $recipient->text_id, 'recipient_user_id' => $recipient->id,
        ])->assertCreated()->json('message.id');
        $unread = $send();
        $seen = $send();
        // 未読バッジは自分が受け取ったDMだけを数える。送信者は相手の既読状況を取得できない。
        $this->getJson('/api/chat/messages')->assertOk()->assertJsonPath('unread_direct_ids', []);
        $this->putJson('/api/chat/messages/read', ['ids' => [$unread]])->assertOk();
        $this->actingAs($recipient)->putJson('/api/chat/messages/read', ['ids' => [$seen]])->assertOk();
        $this->getJson('/api/chat/messages')->assertOk()->assertJsonPath('unread_direct_ids', [$unread])
            ->assertJsonMissingPath('messages.0.recipient_read_at');
        $this->travel(29)->minutes();
        $this->artisan('world:send-notification-emails')->assertSuccessful();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
        $this->travel(1)->minutes();
        $this->artisan('world:send-notification-emails')->assertSuccessful();
        $this->artisan('world:send-notification-emails')->assertSuccessful();
        \Illuminate\Support\Facades\Mail::assertSentCount(1);
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mails\WorldNotificationMail::class,
            fn ($mail) => $mail->hasTo('recipient@example.test') && ! str_contains($mail->body, '個人チャットの本文'));
        $send();
        $this->actingAs($recipient)->patchJson($settings, ['email_enabled' => false])->assertOk();
        $this->travel(31)->minutes();
        $this->artisan('world:send-notification-emails')->assertSuccessful();
        \Illuminate\Support\Facades\Mail::assertSentCount(1);
    }

    public function test_history_limits_each_tab_after_visibility_and_tracks_unread_direct_messages_outside_the_all_tab(): void
    {
        $this->prepareNotificationMail();
        $me = User::create(['name' => '本人']);
        $me->forceFill(['village_id' => 12])->save();
        $friend = User::create(['name' => '相手']);
        $other = User::create(['name' => '別の人']);
        $url = '/api/chat/messages';
        // 全体の最新50件は村30・個人10・全体10。古い個人の送受信も個人タブなら読める。
        $direct = [];
        for ($i = 0; $i < 55; $i++) {
            $direct[] = DB::table('chat_messages')->insertGetId([
                'type' => 4, 'user_id' => $i % 2 ? $friend->id : $me->id,
                'recipient_user_id' => $i % 2 ? $me->id : $friend->id, 'message' => '個人'.$i,
                'recipient_read_at' => $i === 7 ? null : now(),
            ]);
        }
        DB::table('chat_messages')->insert(array_fill(0, 30, ['type' => 2, 'target_id' => 12, 'user_id' => $friend->id, 'message' => '村']));
        DB::table('chat_messages')->insert(array_fill(0, 10, ['type' => 3, 'user_id' => $friend->id, 'message' => '全体']));
        DB::table('chat_messages')->insert(['type' => 2, 'target_id' => 13, 'user_id' => $other->id, 'message' => '別の村']);
        DB::table('chat_messages')->insert(['type' => 4, 'user_id' => $other->id, 'recipient_user_id' => $friend->id, 'message' => '他人宛']);
        $this->getJson($url.'?filter=direct')->assertOk()->assertJsonPath('messages', [])->assertJsonPath('unread_direct_ids', []);
        $this->getJson($url.'?filter=village')->assertOk()->assertJsonPath('messages', []);
        $this->getJson($url.'?filter=global')->assertOk()->assertJsonCount(10, 'messages');
        $this->actingAs($me);
        $all = $this->getJson($url)->assertOk()->assertJsonCount(50, 'messages')
            ->assertJsonPath('unread_direct_ids', [$direct[7]])->json('messages');
        $this->assertSame([4 => 10, 2 => 30, 3 => 10], array_count_values(array_column($all, 'type')));
        $this->getJson($url.'?filter=all')->assertOk()->assertJsonPath('messages', $all);
        $this->getJson($url.'?filter=village&village_id=13')->assertOk()->assertJsonCount(30, 'messages')
            ->assertJsonPath('unread_direct_ids', [$direct[7]]);
        // 相手を指定しても第三者のやり取りは読めず、他の相手の未読は残る。
        $this->getJson($url.'?filter=direct&user_id='.$other->id)->assertOk()
            ->assertJsonPath('messages', [])->assertJsonPath('unread_direct_ids', [$direct[7]])
            ->assertJsonPath('direct_partners.0.id', $friend->id)->assertJsonCount(1, 'direct_partners');
        $personal = $this->getJson($url.'?filter=direct&user_id='.$friend->id)->assertOk()
            ->assertJsonPath('unread_direct_ids', [$direct[7]])->json('messages');
        $this->assertSame(array_slice($direct, -50), array_column($personal, 'id'));
        $this->putJson($url.'/read', ['ids' => [$direct[7]]])->assertOk();
        $this->getJson($url.'?filter=global')->assertOk()->assertJsonPath('unread_direct_ids', []);
        // 「通常」タブも送信時点の閲覧者にのみ開示する。現在地や閲覧者の自己申告は使わない。
        $local = DB::table('chat_messages')->insertGetId(['type' => 1, 'user_id' => $friend->id, 'message' => '近所']);
        DB::table('chat_normal_readers')->insert(['message_id' => $local, 'user_id' => $me->id]);
        $this->getJson($url.'?filter=normal')->assertOk()->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.id', $local);
        $this->actingAs($other)->getJson($url.'?filter=normal&user_id='.$me->id)->assertOk()->assertJsonPath('messages', []);
        $this->getJson($url.'?filter=shout')->assertUnprocessable()->assertJsonValidationErrors('filter');
    }

    public function test_dm_uses_public_id_and_returns_names_in_history_response_and_broadcast(): void
    {
        $sender = User::create(['name' => 'こはる']);
        $outsider = User::create(['name' => 'はち']);
        $recipient = User::create(['name' => 'はち']);
        $sender->forceFill(['avatar' => 'sender.png'])->save();
        $recipient->forceFill(['avatar' => 'receiver.png'])->save();

        $response = $this->actingAs($sender)->postJson('/api/chat/send', [
            'type' => 'direct', 'message' => 'こんにちは',
            'recipient_text_id' => $recipient->text_id, 'recipient_user_id' => $recipient->id,
        ])->assertCreated()
            ->assertJsonPath('message.sender_user_name', 'こはる')
            ->assertJsonPath('message.sender_avatar_url', $sender->avatar_url)
            ->assertJsonPath('message.recipient_avatar_url', $recipient->avatar_url)
            ->assertJsonPath('message.recipient_user_name', 'はち')
            ->assertJsonPath('message.sender_user_text_id', $sender->text_id)
            ->assertJsonPath('message.recipient_user_text_id', $recipient->text_id)
            ->assertJsonPath('message.recipient_user_id', $recipient->id);

        $payload = $response->json('message');
        Event::assertDispatched(ChatMessageEvent::class, fn ($event) => $event->broadcastWith() === $payload
            && array_column($event->broadcastOn(), 'name') === ['private-chat.user.'.$sender->id, 'private-chat.user.'.$recipient->id]);
        $this->assertSame($payload, $this->getJson('/api/chat/messages')->assertOk()->json('messages.0'));

        $this->actingAs($outsider)->getJson('/api/chat/messages')->assertOk()->assertJsonCount(0, 'messages');

        // 旧履歴もユーザーとの関連から現在の表示名と返信用の公開IDを取得する。
        DB::table('chat_messages')->where('id', $payload['id'])->update(['sender_user_text_id' => null]);
        $sender->update(['name' => '小春']);
        $recipient->forceFill(['text_id' => 'new-id'])->save();
        $this->actingAs($recipient)->getJson('/api/chat/messages')->assertOk()
            ->assertJsonPath('messages.0.sender_user_name', '小春')
            ->assertJsonPath('messages.0.recipient_user_text_id', 'new-id')
            ->assertJsonPath('messages.0.sender_user_text_id', $sender->text_id);
    }

    public function test_village_and_global_keep_literal_prefixes_and_only_reach_their_audience(): void
    {
        $sender = User::create(['name' => 'こはる']);
        $sender->forceFill(['village_id' => 12, 'avatar' => 'resident.png'])->save();
        $neighbor = User::create(['name' => '隣村']);
        $neighbor->forceFill(['village_id' => 34])->save();

        $former = User::create(['name' => '移籍済み']);
        $former->forceFill(['village_id' => 12])->save();
        $former->forceFill(['village_id' => 34])->save();

        $villageBody = '** 全体という文字を村に送る';
        $this->actingAs($sender)->postJson('/api/chat/send', [
            'type' => 'village', 'village_id' => 12, 'message' => $villageBody, 'target_id' => 34,
        ])->assertCreated()->assertJsonPath('message.message', $villageBody)
            ->assertJsonPath('message.sender_avatar_url', $sender->avatar_url);
        $this->assertDatabaseHas('chat_messages', ['type' => 2, 'target_id' => 12, 'message' => $villageBody]);
        Event::assertDispatched(ChatMessageEvent::class, fn ($event) =>
            array_column($event->broadcastOn(), 'name') === ['private-chat.user.'.$sender->id]);

        $globalBody = '*#@ '.str_repeat('🌸', 96);
        $this->postJson('/api/chat/send', ['type' => 'global', 'message' => $globalBody])
            ->assertCreated()->assertJsonPath('message.message', $globalBody)->assertJsonPath('message.type', 3)
            ->assertJsonPath('message.sender_avatar_url', null);
        $this->postJson('/api/chat/send', ['type' => 'global', 'message' => $globalBody.'🌸'])
            ->assertUnprocessable()->assertJsonValidationErrors('message');
        Event::assertDispatched(ChatMessageEvent::class, fn ($event) =>
            array_column($event->broadcastOn(), 'name') === ['chat.global']);
        $this->getJson('/api/chat/messages')->assertOk()->assertJsonCount(2, 'messages');
        $this->actingAs($neighbor)->getJson('/api/chat/messages')->assertOk()->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.message', $globalBody);
    }

    public function test_stale_village_draft_cannot_be_sent_to_either_village_after_a_transfer(): void
    {
        // 画面を開いた本人の User は古いまま、別端末から所属村だけを更新した状況を再現する。
        $author = User::create(['name' => '移籍者']);
        $author->forceFill(['village_id' => 12])->save();
        $draft = ['type' => 'village', 'message' => '旧村向けの下書き'];
        $this->actingAs($author)->postJson('/api/chat/send', $draft)
            ->assertUnprocessable()->assertJsonValidationErrors('village_id');
        DB::table('users')->where('id', $author->id)->update(['village_id' => 34]);
        $this->postJson('/api/chat/send', $draft + ['village_id' => 12])->assertConflict();
        $this->assertDatabaseCount('chat_messages', 0);
        Event::assertNotDispatched(ChatMessageEvent::class);

        $this->actingAs($author->fresh())->postJson('/api/chat/send', [
            'type' => 'village', 'village_id' => 34, 'message' => '新村への挨拶',
        ])->assertCreated()->assertJsonPath('message.village_id', 34);
        $this->assertDatabaseCount('chat_messages', 1);
    }

    public function test_village_mention_names_a_current_resident_in_public_to_the_village_without_creating_a_dm(): void
    {
        // 同名でも選んだIDの村民だけを指し、送信後に改名されても発言当時の表示名を残す。
        $this->prepareNotificationMail();
        $author = User::create(['name' => '発言者']);
        $recipient = User::create(['name' => '小春']);
        $reader = User::create(['name' => '小春']);
        foreach ([$author, $recipient, $reader] as $member) {
            $member->forceFill(['village_id' => 12])->save();
        }
        $post = ['type' => 'village', 'village_id' => 12, 'message' => '合流しよう', 'mention_user_id' => $recipient->id];
        $mention = ['id' => $recipient->id, 'name' => '小春'];
        $this->actingAs($author)->postJson('/api/chat/send', $post + ['mention_name' => '偽名'])
            ->assertCreated()->assertJsonPath('message.mention', $mention)->assertJsonPath('message.recipient_user_id', null);
        Event::assertDispatched(ChatMessageEvent::class, fn ($event) =>
            $event->broadcastWith()['mention'] === $mention && count($event->broadcastOn()) === 3);
        $recipient->update(['name' => '新しい名前']);
        foreach ([$recipient, $reader] as $viewer) {
            $this->actingAs($viewer)->getJson('/api/chat/messages?filter=village')->assertOk()
                ->assertJsonPath('messages.0.mention', $mention)->assertJsonPath('unread_direct_ids', []);
        }
        $this->assertDatabaseHas('chat_messages', ['type' => 2, 'target_id' => 12, 'recipient_user_id' => null, 'mail_due_at' => null]);

        // 入力中に相手が移籍した場合や、自分自身・別の種類の部屋への指定を拒否する。
        $recipient->forceFill(['village_id' => 34])->save();
        $this->actingAs($author);
        foreach ([$post, array_replace($post, ['mention_user_id' => $author->id]), array_replace($post, ['type' => 'plaza'])] as $invalid) {
            $this->postJson('/api/chat/send', $invalid)->assertUnprocessable()->assertJsonValidationErrors('mention_user_id');
        }
        $this->assertDatabaseCount('chat_messages', 1);
    }

    public function test_queued_village_message_only_reaches_residents_still_in_that_village(): void
    {
        // 保存後、配信する前に一人転出・一人転入する。転出した発言者本人にも配信しない。
        $author = User::create(['name' => '発言者']);
        $reader = User::create(['name' => '読者']);
        $newcomer = User::create(['name' => '転入者']);
        $author->forceFill(['village_id' => 12])->save();
        $reader->forceFill(['village_id' => 12])->save();
        $this->actingAs($author)->postJson('/api/chat/send', ['type' => 'village', 'village_id' => 12, 'message' => '村の便り'])
            ->assertCreated()->assertJsonPath('message.village_id', 12);
        $author->forceFill(['village_id' => 34])->save();
        $newcomer->forceFill(['village_id' => 12])->save();
        Event::assertDispatched(ChatMessageEvent::class, fn ($event) =>
            $event->broadcastWith()['village_id'] === 12
            && array_column($event->broadcastOn(), 'name') === ['private-chat.user.'.$reader->id]);
        $this->getJson('/api/chat/messages')->assertOk()->assertJsonCount(0, 'messages');
        $this->actingAs($reader)->getJson('/api/chat/messages')->assertOk()->assertJsonPath('messages.0.village_id', 12);
    }

    public function test_invalid_destination_body_and_recipient_are_never_broadcast(): void
    {
        $sender = User::create(['name' => 'こはる']);
        $recipient = User::create(['name' => 'はち']);
        $this->actingAs($sender);
        $direct = ['type' => 'direct', 'message' => '私信'];
        $invalid = [
            [['message' => '** 旧形式'], 'type'],
            [['type' => 'nearby', 'message' => '本文'], 'type'],
            [['type' => 'global', 'message' => str_repeat('花', 101)], 'message'],
            [['type' => 'global', 'message' => '   '], 'message'],
            [['type' => 'global', 'message' => '本文', 'recipient_text_id' => $recipient->text_id], 'recipient_text_id'],
            [['type' => 'village', 'village_id' => 12, 'message' => '未所属'], 'message'],
            [$direct, 'recipient_text_id'],
            [$direct + ['recipient_text_id' => $recipient->text_id], 'recipient_user_id'],
            [$direct + ['recipient_text_id' => $sender->text_id, 'recipient_user_id' => $sender->id], 'recipient_text_id'],
            [$direct + ['recipient_text_id' => $recipient->text_id, 'recipient_user_id' => $sender->id], 'recipient_text_id'],
        ];
        foreach ($invalid as [$payload, $field]) {
            $this->postJson('/api/chat/send', $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $recipient->delete();
        $this->postJson('/api/chat/send', $direct + [
            'recipient_text_id' => $recipient->text_id, 'recipient_user_id' => $recipient->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('recipient_text_id');
        DB::table('chat_bans')->insert(['user_id' => $sender->id]);
        $this->postJson('/api/chat/send', ['type' => 'global', 'message' => '本文'])
            ->assertUnprocessable()->assertJsonValidationErrors('message');
        $this->assertDatabaseCount('chat_messages', 0);
        Event::assertNotDispatched(ChatMessageEvent::class);
    }

    public function test_recipient_confirmation_is_authenticated_exact_and_excludes_self(): void
    {
        $sender = User::create(['name' => 'こはる']);
        $recipient = User::create(['name' => 'はち']);
        $this->getJson('/api/chat/recipient?text_id=abc')->assertUnauthorized();
        $this->postJson('/api/chat/send', ['type' => 'global', 'message' => '本文'])->assertUnauthorized();
        $this->actingAs($sender)->getJson('/api/chat/recipient?text_id='.strtoupper($recipient->text_id))->assertOk()
            ->assertExactJson(['recipient' => $recipient->only(['id', 'name', 'text_id'])]);
        foreach ([$sender->text_id, substr($recipient->text_id, 0, 4), 'unknown', '%'] as $invalidId) {
            $this->getJson('/api/chat/recipient?text_id='.urlencode($invalidId))->assertUnprocessable()
                ->assertJsonValidationErrors('text_id');
        }
    }

    private function locate(User $user, string $cell): string
    {
        $id = (string) \Illuminate\Support\Str::uuid();
        $this->actingAs($user)->putJson('/api/chat/location', ['location_id' => $id, 'cell' => $cell],
            ['X-World-User-Id' => (string) $user->id])->assertNoContent();

        return $id;
    }

    public function test_normal_uses_gps_cells_at_send_time_for_both_delivery_and_history(): void
    {
        // 梅田の中心と5・6ステップの実在セル。近くに住んでいるかは判定に使わない。
        DB::table('villages')->insert(['id' => 10, 'hex_id' => '882e6105edfffff']);
        $sender = User::create(['name' => '送信者']);
        $same = User::create(['name' => '同じ場所']);
        $edge = User::create(['name' => '距離五']);
        $far = User::create(['name' => '距離六']);
        $offline = User::create(['name' => '位置未登録']);
        $expired = User::create(['name' => '更新停止']);
        $far->forceFill(['village_id' => 10])->save();
        $offline->forceFill(['village_id' => 10])->save();
        $this->freezeSecond();
        $this->locate($expired, '882e6105edfffff');
        $this->travel(75)->seconds();
        $this->locate($same, '882e6105edfffff');
        $this->locate($edge, '882e61055bfffff');
        $this->locate($far, '882e610465fffff');
        $token = $this->locate($sender, '882e6105edfffff');
        $id = $this->postJson('/api/chat/send', [
            'type' => 'normal', 'message' => 'こんにちは', 'location_id' => $token,
        ])->assertCreated()->assertJsonPath('message.type', 1)
            ->assertJsonMissingPath('message.origin_h3')->assertJsonMissingPath('message.location_id')
            ->assertJsonMissingPath('message.cell')->json('message.id');
        $this->assertDatabaseHas('chat_messages', ['id' => $id, 'origin_h3' => null, 'target_id' => null]);
        $this->assertDatabaseCount('chat_normal_readers', 3);
        Event::assertDispatched(ChatMessageEvent::class, function ($event) use ($sender, $same, $edge) {
            $channels = array_column($event->broadcastOn(), 'name');
            sort($channels);
            $expected = array_map(fn ($user) => 'private-chat.user.'.$user->id, [$sender, $same, $edge]);
            sort($expected);

            return $channels === $expected && ! str_contains(json_encode($event->broadcastWith()), '882e61');
        });

        // 後から来た人には見せず、移動した受信者には残す。旧区分の行は混ぜない。
        $this->locate($edge, '882e610465fffff');
        $this->locate($far, '882e6105edfffff');
        // 更新前に配信待ちだった発言でも、旧区分を新しい通常チャットに流さない。
        foreach ([1, 8] as $oldType) {
            $oldId = DB::table('chat_messages')->insertGetId([
                'user_id' => $sender->id, 'type' => $oldType, 'target_id' => 1, 'message' => '旧形式',
            ]);
            $queued = new ChatMessageEvent(\App\Models\ChatMessage::findOrFail($oldId), ['chat.user.'.$sender->id]);
            $this->assertSame([], $queued->broadcastOn());
        }
        foreach ([$sender, $same, $edge] as $user) {
            $this->actingAs($user)->getJson('/api/chat/messages')->assertOk()->assertJsonCount(1, 'messages')
                ->assertJsonPath('messages.0.id', $id)->assertJsonMissingPath('messages.0.origin_h3');
        }
        foreach ([$far, $offline, $expired] as $user) {
            $this->actingAs($user)->getJson('/api/chat/messages')->assertOk()->assertJsonPath('messages', []);
        }
        $this->assertDatabaseCount('chat_locations', 5);
    }

    public function test_normal_requires_a_valid_current_registration_and_rejects_old_destinations(): void
    {
        $user = User::create(['name' => '送信者']);
        $token = (string) \Illuminate\Support\Str::uuid();
        $data = ['cell' => '882e6105edfffff', 'location_id' => $token];
        $this->putJson('/api/chat/location', $data)->assertUnauthorized();
        $this->actingAs($user)->putJson('/api/chat/location', $data, ['X-World-User-Id' => '999'])->assertConflict();
        $this->putJson('/api/chat/location', ['cell' => '88fffffffffffff'] + $data, ['X-World-User-Id' => (string) $user->id])
            ->assertUnprocessable()->assertJsonValidationErrors('cell');
        $base = ['type' => 'normal', 'message' => '本文'];
        foreach (['shout_3', 'shout_6'] as $type) {
            $this->postJson('/api/chat/send', ['type' => $type] + $base)->assertUnprocessable()->assertJsonValidationErrors('type');
        }
        $this->postJson('/api/chat/send', $base)->assertUnprocessable()->assertJsonValidationErrors('location_id');
        $this->postJson('/api/chat/send', $base + ['location_id' => $token])->assertUnprocessable();
        $this->postJson('/api/chat/send', ['type' => 'global', 'origin_h3' => $data['cell']] + $base)
            ->assertUnprocessable()->assertJsonValidationErrors('origin_h3');
        $other = User::create(['name' => '他人']);
        $foreign = $this->locate($other, $data['cell']);
        $this->actingAs($user)->postJson('/api/chat/send', $base + ['location_id' => $foreign])->assertUnprocessable();
        $own = $this->locate($user, $data['cell']);
        $this->travel(76)->seconds();
        $this->postJson('/api/chat/send', $base + ['location_id' => $own])->assertUnprocessable();
        $this->assertDatabaseCount('chat_messages', 0);
        Event::assertNotDispatched(ChatMessageEvent::class);
    }

    public function test_leaving_normal_cannot_clear_a_new_registration_or_change_other_chats(): void
    {
        $user = User::create(['name' => '送信者']);
        $old = $this->locate($user, '882e6105edfffff');
        $current = $this->locate($user, '882e610465fffff');
        $headers = ['X-World-User-Id' => (string) $user->id];
        $this->deleteJson('/api/chat/location', ['location_id' => $old], $headers)->assertNoContent();
        $this->assertDatabaseHas('chat_locations', ['user_id' => $user->id, 'location_id' => $current]);
        $this->deleteJson('/api/chat/location', ['location_id' => $current], $headers)->assertNoContent();
        $this->assertDatabaseCount('chat_locations', 0);
        $this->postJson('/api/chat/send', ['type' => 'normal', 'message' => '本文', 'location_id' => $current])->assertUnprocessable();
        $this->postJson('/api/chat/send', ['type' => 'global', 'message' => '本文'])->assertCreated();
    }
}

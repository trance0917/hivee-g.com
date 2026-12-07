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
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, text_id TEXT, village_id INTEGER,
            created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        DB::statement('CREATE TABLE villages (id INTEGER PRIMARY KEY, hex_id TEXT UNIQUE)');
        DB::statement('CREATE TABLE chat_bans (user_id INTEGER, expires_at TEXT)');
        DB::statement('CREATE TABLE chat_messages (id INTEGER PRIMARY KEY, type INTEGER, user_id INTEGER,
            sender_user_text_id TEXT, recipient_user_id INTEGER, recipient_user_text_id TEXT, target_id INTEGER,
            message TEXT, origin_h3 TEXT, ip_address TEXT, user_agent TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT)');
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
        $this->putJson('/api/chat/messages/read', ['ids' => [$unread]])->assertOk();
        $this->actingAs($recipient)->putJson('/api/chat/messages/read', ['ids' => [$seen]])->assertOk();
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

    public function test_dm_uses_public_id_and_returns_names_in_history_response_and_broadcast(): void
    {
        $sender = User::create(['name' => 'こはる']);
        $outsider = User::create(['name' => 'はち']);
        $recipient = User::create(['name' => 'はち']);

        $response = $this->actingAs($sender)->postJson('/api/chat/send', [
            'type' => 'direct', 'message' => 'こんにちは',
            'recipient_text_id' => $recipient->text_id, 'recipient_user_id' => $recipient->id,
        ])->assertCreated()
            ->assertJsonPath('message.sender_user_name', 'こはる')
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
        $sender->forceFill(['village_id' => 12])->save();
        $neighbor = User::create(['name' => '隣村']);
        $neighbor->forceFill(['village_id' => 34])->save();

        $former = User::create(['name' => '移籍済み']);
        $former->forceFill(['village_id' => 12])->save();
        $former->forceFill(['village_id' => 34])->save();

        $villageBody = '** 全体という文字を村に送る';
        $this->actingAs($sender)->postJson('/api/chat/send', [
            'type' => 'village', 'message' => $villageBody, 'target_id' => 34,
        ])->assertCreated()->assertJsonPath('message.message', $villageBody);
        $this->assertDatabaseHas('chat_messages', ['type' => 2, 'target_id' => 12, 'message' => $villageBody]);
        Event::assertDispatched(ChatMessageEvent::class, fn ($event) =>
            array_column($event->broadcastOn(), 'name') === ['private-chat.user.'.$sender->id]);

        $globalBody = '*#@ '.str_repeat('🌸', 96);
        $this->postJson('/api/chat/send', ['type' => 'global', 'message' => $globalBody])
            ->assertCreated()->assertJsonPath('message.message', $globalBody)->assertJsonPath('message.type', 3);
        $this->postJson('/api/chat/send', ['type' => 'global', 'message' => $globalBody.'🌸'])
            ->assertUnprocessable()->assertJsonValidationErrors('message');
        Event::assertDispatched(ChatMessageEvent::class, fn ($event) =>
            array_column($event->broadcastOn(), 'name') === ['chat.global']);
        $this->getJson('/api/chat/messages')->assertOk()->assertJsonCount(2, 'messages');
        $this->actingAs($neighbor)->getJson('/api/chat/messages')->assertOk()->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.message', $globalBody);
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
            [['type' => 'village', 'message' => '未所属'], 'message'],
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

    public function test_shouts_follow_the_current_cell_and_village_membership_for_delivery_and_history(): void
    {
        // 梅田の中心、周囲2・3・5・6ステップにある実在のH3セル。
        DB::table('villages')->insert([
            ['id' => 10, 'hex_id' => '882e6105edfffff'],
            ['id' => 12, 'hex_id' => '882e610511fffff'],
            ['id' => 13, 'hex_id' => '882e610519fffff'],
            ['id' => 15, 'hex_id' => '882e61055bfffff'],
            ['id' => 16, 'hex_id' => '882e610465fffff'],
        ]);
        $sender = User::create(['name' => '送信者']);
        $sender->forceFill(['village_id' => 16])->save();
        $guest = User::create(['name' => '村未登録']);

        $this->actingAs($sender);
        $residents = [];
        foreach ([10, 12, 13, 15, 16] as $village) {
            $resident = User::create(['name' => '村人']);
            $resident->forceFill(['village_id' => $village])->save();
            $residents[$village] = $resident;
        }
        foreach ([['shout_3', 7, [10, 12]], ['shout_6', 8, [10, 12, 13, 15]]] as [$type, $code, $villages]) {
            $response = $this->postJson('/api/chat/send', [
                'type' => $type,
                'message' => 'こんにちは',
                'origin_h3' => '882e6105edfffff',
                'target_id' => 16,
            ])->assertCreated()->assertJsonPath('message.type', $code)
                ->assertJsonMissingPath('message.origin_h3');
            $id = $response->json('message.id');
            $this->assertDatabaseHas('chat_messages', ['id' => $id, 'type' => $code,
                'origin_h3' => '882e6105edfffff', 'target_id' => null]);
            $expected = array_map(fn ($village) => 'private-chat.user.'.$residents[$village]->id, $villages);
            $expected[] = 'private-chat.user.'.$sender->id;
            sort($expected);
            Event::assertDispatched(ChatMessageEvent::class, function ($event) use ($id, $expected) {
                $channels = array_column($event->broadcastOn(), 'name');
                sort($channels);

                return $event->broadcastWith()['id'] === $id && $channels === $expected
                    && ! array_key_exists('origin_h3', $event->broadcastWith());
            });
        }

        // 同じ投稿を村の数だけDBに複製しない。本人には常に自分の投稿を表示する。
        $this->assertDatabaseCount('chat_messages', 2);
        $this->getJson('/api/chat/messages')->assertOk()->assertJsonCount(2, 'messages');
        foreach ([10 => [7, 8], 12 => [7, 8], 13 => [8], 15 => [8], 16 => []] as $village => $visible) {
            $resident = $residents[$village];
            $history = $this->actingAs($resident)->getJson('/api/chat/messages')->assertOk()->json('messages');
            $this->assertSame($visible, array_column($history, 'type'));
            foreach ($history as $message) {
                $this->assertArrayNotHasKey('origin_h3', $message);
            }
        }
        $this->actingAs($guest)->getJson('/api/chat/messages')->assertOk()->assertJsonCount(0, 'messages');
    }

    public function test_shouts_reject_missing_or_invalid_h3_and_unregistered_areas_without_posting(): void
    {
        $sender = User::create(['name' => '送信者']);
        $base = ['type' => 'shout_3', 'message' => '本文'];
        foreach ([[], ['origin_h3' => '000000000000000'], ['origin_h3' => '882e6105edfffff']] as $extra) {
            $this->actingAs($sender)->postJson('/api/chat/send', $base + $extra)
                ->assertUnprocessable()->assertJsonValidationErrors('origin_h3');
        }
        $this->postJson('/api/chat/send', ['type' => 'global', 'message' => '本文', 'origin_h3' => '882e6105edfffff'])
            ->assertUnprocessable()->assertJsonValidationErrors('origin_h3');
        $this->assertDatabaseCount('chat_messages', 0);
        Event::assertNotDispatched(ChatMessageEvent::class);
    }

    public function test_both_shout_sizes_share_the_rate_limit(): void
    {
        DB::table('villages')->insert(['id' => 10, 'hex_id' => '882e6105edfffff']);
        $sender = User::create(['name' => '送信者']);
        $this->actingAs($sender);
        $payload = ['message' => '本文', 'origin_h3' => '882e6105edfffff'];
        foreach (['shout_3', 'shout_6', 'shout_3'] as $type) {
            $this->postJson('/api/chat/send', $payload + ['type' => $type])->assertCreated();
        }
        $this->postJson('/api/chat/send', $payload + ['type' => 'shout_6'])->assertTooManyRequests();
        $this->postJson('/api/chat/send', ['type' => 'global', 'message' => '本文'])->assertCreated();
        $this->assertDatabaseCount('chat_messages', 4);
    }
}

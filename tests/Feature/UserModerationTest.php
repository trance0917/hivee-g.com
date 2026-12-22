<?php

namespace Tests\Feature;

use App\Events\ChatMessage;
use App\Models\User;
use App\Models\UserReport;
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
        DB::statement('CREATE TABLE villages (id INTEGER PRIMARY KEY, hex_id TEXT UNIQUE)');
        DB::statement('CREATE TABLE chat_messages (id INTEGER PRIMARY KEY, type INTEGER, user_id INTEGER,
            sender_user_text_id TEXT, recipient_user_id INTEGER, recipient_user_text_id TEXT, target_id INTEGER,
            message TEXT, origin_h3 TEXT, ip_address TEXT, user_agent TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        (require database_path('migrations/2026_10_13_233548_create_notifications_table.php'))->up();
        (require database_path('migrations/2026_11_01_130600_create_chat_bans_table.php'))->up();
        (require database_path('migrations/2026_12_07_010000_create_user_follows.php'))->up();
        (require database_path('migrations/2026_12_07_040000_add_world_notification_settings.php'))->up();
        (require database_path('migrations/2026_12_18_010000_create_user_moderation_tables.php'))->up();
        (require database_path('migrations/2026_12_19_031000_create_normal_chat_tables.php'))->up();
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
        foreach ([['type' => 'village'], ['type' => 'normal', 'location_id' => $this->nearby($this->author)]] as $payload) {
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
        foreach ([['type' => 'village'], $normal] as $payload) {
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

<?php

namespace Tests\Feature;

use App\Events\ChatMessage as ChatMessageEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ChatDisplayNameTest extends TestCase
{
    public function test_dm_uses_public_id_and_returns_names_in_history_response_and_broadcast(): void
    {
        // テスト用SQLiteに、DMの送受信で使う列だけを用意する。
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, text_id TEXT, village_id INTEGER,
            created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        DB::statement('CREATE TABLE chat_bans (user_id INTEGER, expires_at TEXT)');
        DB::statement('CREATE TABLE chat_messages (id INTEGER PRIMARY KEY, type INTEGER, user_id INTEGER,
            sender_user_text_id TEXT, recipient_user_id INTEGER, recipient_user_text_id TEXT, target_id INTEGER,
            message TEXT, origin_h3 TEXT, ip_address TEXT, user_agent TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        Event::fake([ChatMessageEvent::class]);
        $sender = User::create(['name' => 'こはる']);
        User::create(['name' => 'はち']);
        $recipient = User::create(['name' => 'はち']);

        $response = $this->actingAs($sender)->postJson('/api/chat/send', [
            'message' => '@'.$recipient->text_id.' こんにちは',
        ])->assertCreated()
            ->assertJsonPath('message.sender_user_name', 'こはる')
            ->assertJsonPath('message.recipient_user_name', 'はち')
            ->assertJsonPath('message.sender_user_text_id', $sender->text_id)
            ->assertJsonPath('message.recipient_user_text_id', $recipient->text_id)
            ->assertJsonPath('message.recipient_user_id', $recipient->id);

        $payload = $response->json('message');
        Event::assertDispatched(ChatMessageEvent::class, fn ($event) => $event->broadcastWith() === $payload);
        $this->assertSame($payload, $this->getJson('/api/chat/messages')->assertOk()->json('messages.0'));

        // 旧履歴もユーザーとの関連から現在の表示名と返信用の公開IDを取得する。
        DB::table('chat_messages')->where('id', $payload['id'])->update(['sender_user_text_id' => null]);
        $sender->update(['name' => '小春']);
        $this->actingAs($recipient)->getJson('/api/chat/messages')->assertOk()
            ->assertJsonPath('messages.0.sender_user_name', '小春')
            ->assertJsonPath('messages.0.sender_user_text_id', $sender->text_id);
    }
}

<?php

namespace Tests\Feature;

use App\Events\ChatMessage;
use App\Models\ChatBan;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ChatControlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['settings.username' => 'admin', 'settings.password' => 'secret']);
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-02 12:00:00'));
        // チャットの履歴はユーザーのサムネイルも一括で読み込む。
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, text_id TEXT, village_id INTEGER, avatar TEXT,
            created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        (require database_path('migrations/2026_11_01_130600_create_chat_bans_table.php'))->up();
        // 茶禁中も閲覧できる履歴には、本人のミュート設定を適用する。
        (require database_path('migrations/2026_12_18_010000_create_user_moderation_tables.php'))->up();
        DB::statement('CREATE TABLE chat_messages (id INTEGER PRIMARY KEY, type INTEGER, user_id INTEGER,
            sender_user_text_id TEXT, recipient_user_id INTEGER, recipient_user_text_id TEXT, target_id INTEGER,
            message TEXT, origin_h3 TEXT, ip_address TEXT, user_agent TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        // 送信禁止中でも通常を含む履歴の閲覧は可能。
        (require database_path('migrations/2026_12_19_031000_create_normal_chat_tables.php'))->up();
        Event::fake([ChatMessage::class]);
    }

    public function test_list_filters_names_and_literal_public_ids_with_fifty_users_per_page(): void
    {
        foreach (range(1, 51) as $id) {
            DB::table('users')->insert(['id' => $id, 'name' => '村人'.$id, 'text_id' => 'test_'.$id]);
        }
        DB::table('users')->insert(['id' => 52, 'name' => '案内人', 'text_id' => 'testX52']);
        $this->withBasicAuth('admin', 'secret');
        $this->get('/settings/chat-control?q=村人')->assertOk()->assertSee('村人50')->assertDontSee('村人51')
            ->assertSee('次の50件')->assertDontSee('案内人');
        $this->get('/settings/chat-control?q=test_&page=2')->assertOk()->assertSee('村人51')
            ->assertDontSee('村人50')->assertDontSee('案内人')->assertSee('前の50件');
        $this->get('/settings/chat-control?q=nomatch')->assertOk()->assertSee('該当するユーザーはいません');
    }

    public function test_admin_can_set_replace_and_release_a_ban_while_preserving_history(): void
    {
        $user = User::create(['name' => '小春']);
        $this->withBasicAuth('admin', 'secret');
        $path = '/settings/chat-control/'.$user->id.'?q=小春&page=1';
        $list = route('settings.chat-control.index', ['q' => '小春', 'page' => 1]);
        foreach ([['minutes', 30, '残り30分'], ['hours', 8, '残り8時間'], ['days', 2, '残り2日']] as [$unit, $duration, $label]) {
            $this->put($path, compact('duration', 'unit'))->assertRedirect($list);
            $this->get($list)->assertOk()->assertSee('禁止中（'.$label.'）')->assertSee('解除');
            $this->assertSame(1, ChatBan::query()->active()->count());
        }
        foreach ([['duration' => 0, 'unit' => 'days'], ['duration' => '1.5', 'unit' => 'hours'],
            ['duration' => 1, 'unit' => 'weeks'], ['duration' => '9999999999999', 'unit' => 'days']] as $invalid) {
            $this->putJson($path, $invalid)->assertUnprocessable();
        }
        $this->assertSame('残り2日', $user->activeChatBan()->firstOrFail()->remainingLabel());
        $this->delete($path)->assertRedirect($list);
        $this->get($list)->assertOk()->assertSee('送信可')->assertDontSee('禁止中');
        $this->assertDatabaseCount('chat_bans', 3);
        $this->assertSame(0, ChatBan::query()->active()->count());
        $this->actingAs($user)->postJson('/api/chat/send', ['type' => 'global', 'message' => '解除後'])->assertCreated();
    }

    public function test_reason_is_optional_and_preserved_in_ban_history(): void
    {
        $user = User::create(['name' => '小春']);
        $this->withBasicAuth('admin', 'secret');
        $path = '/settings/chat-control/'.$user->id;
        $period = ['unit' => 'minutes', 'duration' => 30];
        $reason = str_repeat('理', 500);
        $this->put($path, $period + ['reason' => $reason])->assertRedirect();
        $original = $user->activeChatBan()->firstOrFail();
        $this->assertSame($reason, $original->reason);
        $this->get('/settings/chat-control')->assertOk()->assertSee($reason);
        $this->putJson($path, $period + ['reason' => $reason.'由'])->assertJsonValidationErrors('reason');
        $this->put($path, $period + ['reason' => ''])->assertRedirect();
        $this->assertNull($user->activeChatBan()->firstOrFail()->reason);
        $this->assertSame($reason, $original->refresh()->reason);
    }

    public function test_all_chat_destinations_report_remaining_time_until_expiry(): void
    {
        $user = User::create(['name' => '小春']);
        ChatBan::create(['user_id' => $user->id, 'expires_at' => now()->addDay()]);
        $this->actingAs($user);
        // 村と交流広場では選択中の村を明示しても茶禁が優先される。
        foreach (['village', 'plaza', 'global', 'direct', 'normal'] as $type) {
            $target = in_array($type, ['village', 'plaza'], true) ? ['village_id' => 10] : [];
            $this->postJson('/api/chat/send', ['type' => $type, 'message' => '本文'] + $target)->assertUnprocessable()
                ->assertJsonPath('errors.message.0', '現在あなたはチャットが禁止されています（残り1日）。');
        }
        $this->travel(23)->hours();
        $this->postJson('/api/chat/send', ['type' => 'global', 'message' => '本文'])->assertUnprocessable()
            ->assertJsonPath('errors.message.0', '現在あなたはチャットが禁止されています（残り1時間）。');
        $this->travel(3599)->seconds();
        $this->postJson('/api/chat/send', ['type' => 'global', 'message' => '本文'])->assertUnprocessable()
            ->assertJsonPath('errors.message.0', '現在あなたはチャットが禁止されています（残り1分）。');
        $this->getJson('/api/chat/messages')->assertOk();
        $this->assertDatabaseCount('chat_messages', 0);
        Event::assertNotDispatched(ChatMessage::class);
        $this->travel(1)->second();
        $this->postJson('/api/chat/send', ['type' => 'global', 'message' => '期限後'])->assertCreated();
    }

    public function test_existing_overlapping_bans_use_the_longest_term_and_can_be_lifted_together(): void
    {
        $user = User::create(['name' => '小春']);
        foreach ([now()->addMinutes(3), now()->addMinutes(61)] as $expiresAt) {
            ChatBan::create(['user_id' => $user->id, 'expires_at' => $expiresAt]);
        }
        $this->assertSame('残り2時間', $user->activeChatBan()->firstOrFail()->remainingLabel());
        ChatBan::create(['user_id' => $user->id, 'expires_at' => null]);
        $this->actingAs($user)->postJson('/api/chat/send', ['type' => 'global', 'message' => '本文'])
            ->assertUnprocessable()->assertJsonPath('errors.message.0', '現在あなたはチャットが禁止されています（無期限）。');
        $this->withBasicAuth('admin', 'secret')->delete('/settings/chat-control/'.$user->id)->assertRedirect();
        $this->assertSame(0, ChatBan::query()->active()->count());
    }
}

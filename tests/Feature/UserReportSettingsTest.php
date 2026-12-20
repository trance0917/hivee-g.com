<?php

namespace Tests\Feature;

use App\Models\UserReport;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UserReportSettingsTest extends TestCase
{
    private UserReport $report;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['settings.username' => 'admin', 'settings.password' => 'secret']);
        // 既存のチャット禁止との連携だけを、テスト用のメモリDBで確認する。
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, text_id TEXT, avatar TEXT, deleted_at TEXT)');
        (require database_path('migrations/2026_12_19_020000_add_bio_to_users.php'))->up();
        (require database_path('migrations/2026_11_01_130600_create_chat_bans_table.php'))->up();
        (require database_path('migrations/2026_12_18_010000_create_user_moderation_tables.php'))->up();
        DB::table('users')->insert([
            ['id' => 1, 'name' => '通報した人', 'text_id' => 'reporter'],
            ['id' => 2, 'name' => '春風', 'text_id' => 'spring'],
            ['id' => 3, 'name' => '春風', 'text_id' => 'spring_2'],
        ]);
        $this->report = UserReport::create([
            'reporter_id' => 1, 'reported_user_id' => 2, 'reason' => 'abuse',
            'source' => 'chat', 'message_id' => 84, 'details' => '補足の説明',
            'evidence' => [
                // 一覧に出す分類名「チャットの発言」と、過去の通報で保存済みの本文を区別する。
                'channel' => '個人', 'body' => '<script>過去の本文</script>', 'sent_at' => '2026-12-18T10:00:00+09:00',
            ],
        ]);
    }

    public function test_only_settings_admin_can_open_or_review_reports(): void
    {
        $this->get('/settings/reports')->assertUnauthorized();
        $this->get('/settings/reports/1')->assertUnauthorized();
        $this->put('/settings/reports/1', ['status' => 'resolved'])->assertUnauthorized();
        $this->assertSame('pending', $this->report->refresh()->status);
        $this->withBasicAuth('admin', 'secret');
        $this->get('/settings')->assertOk()->assertSee('/settings/reports');
        $this->get('/settings/reports/9999')->assertNotFound();
    }

    public function test_only_details_show_the_reported_message_and_chat_control_targets_the_exact_user(): void
    {
        $this->withBasicAuth('admin', 'secret');
        $this->get('/settings/reports')->assertOk()
            ->assertSee('通報した人')->assertSee('@reporter')->assertSee('春風')->assertSee('@spring')
            ->assertSee(UserReport::REASONS['abuse'])->assertSee('チャットの発言')
            ->assertDontSee('補足の説明')->assertDontSee('過去の本文');
        $this->get('/settings/reports/1')->assertOk()->assertSee('補足の説明')->assertSee('個人')
            ->assertSee('<script>過去の本文</script>')->assertDontSee('<script>過去の本文</script>', false)
            ->assertSee('/settings/chat-control?user_id=2');
        $this->get('/settings/chat-control?user_id=2')->assertOk()->assertSee('@spring')
            ->assertDontSee('@spring_2')->assertDontSee('@reporter');
        $this->assertDatabaseCount('chat_bans', 0);
    }

    public function test_admin_can_review_reopen_and_filter_without_changing_evidence_or_banning(): void
    {
        $this->withBasicAuth('admin', 'secret');
        $path = '/settings/reports/1';
        $version = $this->get($path)->assertOk()->viewData('version');
        $evidence = $this->report->evidence;
        $this->put($path, [
            'version' => $version, 'status' => 'resolved', 'admin_note' => '確認済み',
            'evidence' => [], 'reported_user_id' => 3,
        ])->assertRedirect();
        $reviewedAt = $this->report->refresh()->reviewed_at;
        $this->assertNotNull($reviewedAt);
        $this->assertSame('resolved', $this->report->status);
        $this->assertSame($evidence, $this->report->evidence);
        $this->assertSame(2, $this->report->reported_user_id);
        $this->get('/settings/reports')->assertOk()->assertSee('該当する通報はありません');
        $this->get('/settings/reports?filter=resolved')->assertOk()->assertSee('@spring')->assertDontSee('確認済み');
        $this->get('/settings/reports?filter=all')->assertOk()->assertSee('@spring');

        // 先に保存された内容を古い画面から上書きできないことを確認する。
        $this->put($path, ['version' => $version, 'status' => 'dismissed', 'admin_note' => '古い画面'])
            ->assertSessionHasErrors('version');
        $this->assertSame('確認済み', $this->report->refresh()->admin_note);
        $this->travel(2)->minutes();
        $version = $this->get($path)->assertSee('確認済み')->viewData('version');
        $this->put($path, ['version' => $version, 'status' => 'resolved', 'admin_note' => '補足'])->assertRedirect();
        $this->assertTrue($reviewedAt->equalTo($this->report->refresh()->reviewed_at));
        $version = $this->get($path)->assertSee('補足')->viewData('version');
        $this->put($path, ['version' => $version, 'status' => 'dismissed'])->assertRedirect();
        $this->get('/settings/reports?filter=dismissed')->assertOk()->assertSee('@spring');
        $version = $this->get($path)->assertOk()->viewData('version');
        $this->put($path, ['version' => $version, 'status' => 'pending', 'admin_note' => ''])->assertRedirect();
        $this->assertNull($this->report->refresh()->reviewed_at);
        $this->assertNull($this->report->admin_note);
        $this->assertDatabaseCount('chat_bans', 0);
    }

    public function test_invalid_review_is_rejected(): void
    {
        $this->withBasicAuth('admin', 'secret');
        $this->putJson('/settings/reports/1', ['status' => 'banned', 'admin_note' => str_repeat('長', 2001)])
            ->assertUnprocessable()->assertJsonValidationErrors(['version', 'status', 'admin_note']);
        $this->assertSame('pending', $this->report->refresh()->status);
    }

    public function test_review_preserves_the_selected_filter_and_page(): void
    {
        // 一覧の2ページ目から開いた後も、対応を保存して同じ一覧へ戻れること。
        DB::table('user_reports')->insert(array_fill(0, 25, [
            'reporter_id' => 1, 'reported_user_id' => 2, 'source' => 'profile', 'reason' => 'spam',
        ]));
        $this->withBasicAuth('admin', 'secret');
        $list = route('settings.reports.index', ['filter' => 'all', 'page' => 2]);
        $detail = route('settings.reports.show', ['report' => 1, 'filter' => 'all', 'page' => 2]);
        $this->get('/settings/reports?filter=all')->assertOk()->assertSee($list);
        $this->get($list)->assertOk()->assertSee($detail);
        $version = $this->get($detail)->assertOk()->assertSee($list)->viewData('version');
        $this->put($detail, ['version' => $version, 'status' => 'resolved'])->assertRedirect($detail);
    }

    public function test_profile_and_boss_reports_remain_readable_after_withdrawal_and_deletion(): void
    {
        $profile = UserReport::create([
            'reporter_id' => 1, 'reported_user_id' => 2, 'source' => 'profile', 'reason' => 'profile',
        ]);
        $boss = UserReport::create([
            'reporter_id' => 1, 'reported_user_id' => 2, 'source' => 'boss', 'reason' => 'spam', 'message_id' => 84,
            'evidence' => ['channel' => '討伐', 'event_id' => 13, 'body' => '討伐中の発言'],
        ]);
        // プロフィール通報でも画像の複製は保存せず、詳細で現在の画像だけを確認する。
        // 自己紹介のHTMLは実行されず、退会後は画像と同じく表示されない。
        DB::table('users')->where('id', 2)->update(['avatar' => 'avatar-spring.png', 'bio' => '<b>春の村</b>']);
        $this->withBasicAuth('admin', 'secret');
        $this->get('/settings/reports/'.$profile->id)->assertOk()->assertSee('現在のプロフィール画像')
            ->assertSee('/storage/users/2/avatar-spring.png')->assertSee('現在の自己紹介')
            ->assertSee('<b>春の村</b>')->assertDontSee('<b>春の村</b>', false);
        $this->get('/settings/reports')->assertDontSee('avatar-spring.png')->assertDontSee('春の村');
        DB::table('users')->where('id', 2)->update(['deleted_at' => now()]);
        DB::table('users')->where('id', 1)->delete();
        $this->get('/settings/reports')->assertOk()->assertSee('退会済み')->assertDontSee('@spring')->assertDontSee('@reporter');
        $this->get('/settings/reports/'.$profile->id)->assertOk()->assertSee('通報対象　プロフィール')->assertDontSee('春の村')
            ->assertDontSee('通報された発言')->assertDontSee('/settings/chat-control');
        $this->get('/settings/reports/'.$boss->id)->assertOk()->assertSee('討伐 #13')->assertSee('討伐中の発言')
            ->assertDontSee('/settings/chat-control');
    }
}

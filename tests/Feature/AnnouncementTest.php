<?php

namespace Tests\Feature;

use App\Models\Announcement;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AnnouncementTest extends TestCase
{
    private const ADMIN = '/settings/announcements';

    private const API = '/api/announcements';

    protected function setUp(): void
    {
        parent::setUp();
        // 実際のトップへ記事を公開しないように、テスト内のメモリDBだけにテーブルを作る。
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        (require database_path('migrations/2026_12_20_020000_create_announcements_table.php'))->up();
        config(['settings.username' => 'staff', 'settings.password' => 'test-only']);
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 20)->setTime(12, 0, 0));
    }

    private function article(): array
    {
        return ['title' => '更新のお知らせ', 'body' => "ひとつめ\nふたつめ", 'category' => 'update', 'action' => 'publish'];
    }

    public function test_only_admin_can_manage_posts_and_invalid_input_is_not_saved(): void
    {
        foreach (['', '/create', '/1/edit'] as $path) {
            $this->get(self::ADMIN.$path)->assertUnauthorized();
        }
        $this->post(self::ADMIN, $this->article())->assertUnauthorized();
        $this->put(self::ADMIN.'/1', $this->article())->assertUnauthorized();
        $this->getJson(self::API)->assertOk()->assertExactJson(['items' => [], 'has_more' => false]);
        $this->withBasicAuth('staff', 'test-only')->get(self::ADMIN.'/create')->assertOk();
        $this->postJson(self::ADMIN, ['title' => str_repeat('あ', 101), 'body' => str_repeat('い', 5001),
            'action' => 'invalid', 'category' => 'invalid', 'published_at' => '2026-02-31T10:00'])
            ->assertUnprocessable()->assertJsonValidationErrors(['title', 'body', 'category', 'action', 'published_at']);
        $this->assertDatabaseCount('announcements', 0);
    }

    public function test_draft_schedule_exact_japan_time_and_withdrawal(): void
    {
        $this->withBasicAuth('staff', 'test-only');
        $when = '2026-12-20T12:15';
        $params = ['published_at' => $when] + $this->article();
        $this->post(self::ADMIN, ['action' => 'draft'] + $params)->assertRedirect(self::ADMIN);
        $url = self::ADMIN.'/'.Announcement::sole()->id;
        $this->assertNull(Announcement::sole()->published_at);
        $this->get(self::ADMIN)->assertOk()->assertSeeText('下書き');
        $this->get($url.'/edit')->assertOk()->assertSee('value="更新のお知らせ"', false);
        $this->getJson(self::API)->assertJsonCount(0, 'items');
        $this->put($url, $params)->assertRedirect(self::ADMIN);
        $this->get(self::ADMIN)->assertOk()->assertSeeText('公開予約');
        $this->travelTo(now()->setTime(12, 14, 59));
        $this->getJson(self::API)->assertJsonCount(0, 'items')->assertDontSee('更新のお知らせ');
        $this->travelTo(now()->setTime(12, 15));
        $this->getJson(self::API)->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.published_at', '2026-12-20T12:15:00+09:00')
            ->assertJsonPath('items.0.body', $params['body'])
            ->assertJsonPath('items.0.category', 'アップデート');
        $this->put($url, ['action' => 'draft'] + $params)->assertRedirect(self::ADMIN);
        $this->getJson(self::API)->assertJsonCount(0, 'items');
        $this->assertDatabaseCount('announcements', 1);
    }

    public function test_immediate_publication_stable_pagination_and_escaped_editing(): void
    {
        $this->withBasicAuth('staff', 'test-only');
        // 同じ分の公開順が、本文の編集で入れ替わらないことも確認する。
        $this->travelTo(now()->setTime(12, 0, 35));
        for ($i = 1; $i <= 6; $i++) {
            $this->post(self::ADMIN, ['title' => '投稿'.$i, 'published_at' => ''] + $this->article())->assertRedirect(self::ADMIN);
        }
        $this->getJson(self::API)->assertOk()->assertJsonCount(5, 'items')->assertJsonPath('items.0.title', '投稿6')
            ->assertJsonPath('has_more', true);
        $this->getJson(self::API.'?page=2')->assertJsonCount(1, 'items')->assertJsonPath('items.0.title', '投稿1')
            ->assertJsonPath('has_more', false);
        $this->getJson(self::API.'?page=0')->assertUnprocessable();
        $this->put(self::ADMIN.'/6', ['title' => '<b>新しいタイトル</b>', 'body' => '</textarea><hr>',
            'published_at' => '2026-12-20T12:00'] + $this->article())
            ->assertRedirect(self::ADMIN);
        $this->getJson(self::API)->assertJsonPath('items.0.id', 6)->assertJsonPath('items.0.published_at', '2026-12-20T12:00:35+09:00');
        $this->get(self::ADMIN.'/6/edit')->assertOk()->assertSee('&lt;/textarea&gt;&lt;hr&gt;', false);
        $this->get(self::ADMIN)->assertOk()->assertSee('&lt;b&gt;新しいタイトル&lt;/b&gt;', false);
    }
}

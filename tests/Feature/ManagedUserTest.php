<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use App\Services\ManagedLogin;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

final class ManagedUserTest extends TestCase
{
    private const LIST = '/settings/users';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['settings.username' => 'operator', 'settings.password' => 'for-testing']);
        // 実ユーザーに触れず、既存ユーザーへの区分追加と新規作成を同じ移行処理で検証する。
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, text_id TEXT UNIQUE COLLATE NOCASE,
            email TEXT, password TEXT, email_verified_at TEXT, avatar TEXT, village_id INTEGER, remember_token TEXT,
            created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        DB::statement('CREATE TABLE notifications (id INTEGER PRIMARY KEY, user_id INTEGER, notification_type INTEGER,
            created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE characters (id INTEGER PRIMARY KEY, user_id INTEGER, specialty INTEGER)');
        DB::statement('CREATE TABLE villages (id INTEGER PRIMARY KEY, name TEXT, terrain_code TEXT)');
        DB::statement('CREATE TABLE terrains (code TEXT PRIMARY KEY, name TEXT)');
        DB::table('users')->insert(['id' => 1, 'name' => '村人一', 'text_id' => 'one_1',
            'email' => 'private@example.com', 'remember_token' => 'keep-me', 'village_id' => 1]);
        DB::table('villages')->insert(['id' => 1, 'name' => '花の村']);
        (require database_path('migrations/2026_12_20_010000_mark_test_users.php'))->up();
    }

    private function admin(): void
    {
        $this->withBasicAuth('operator', 'for-testing');
    }

    public function test_game_login_does_not_authorize_any_settings_user_action(): void
    {
        $this->actingAs(User::findOrFail(1));
        $this->get(self::LIST)->assertUnauthorized();
        $this->get(self::LIST.'/create')->assertUnauthorized();
        $this->post(self::LIST)->assertUnauthorized();
        $this->post(self::LIST.'/2/login')->assertUnauthorized();
        $this->post(self::LIST.'/leave')->assertUnauthorized();
        $this->admin();
        $this->post(self::LIST.'/leave')->assertConflict();
        $this->get(self::LIST.'/1/login')->assertStatus(404);
        $this->assertAuthenticatedAs(User::findOrFail(1));
        config(['settings.password' => null]);
        $this->post(self::LIST.'/1/login')->assertStatus(503);
    }

    public function test_admin_can_create_search_and_use_a_test_user_without_social_credentials(): void
    {
        $this->admin();
        $this->get('/settings')->assertSee('ユーザー一覧')->assertSee('テストユーザーを作成');
        $this->get(self::LIST.'/create')->assertOk()->assertSee('test-')->assertSee('公開ID');
        $data = ['name' => '妖精テスト', 'text_id' => 'QA_User-1', 'email' => 'private@example.com',
            'password' => 'given', 'village_id' => 1, 'is_test_user' => false];
        $this->post(self::LIST, $data)->assertRedirect(self::LIST.'?kind=test');
        $user = User::where('text_id', 'qa_user-1')->firstOrFail();
        $this->assertTrue($user->is_test_user);
        $this->assertArrayNotHasKey('is_test_user', $user->toArray());
        $this->assertSame('', $user->email);
        $this->assertNull($user->village_id);
        $this->assertNull($user->email_verified_at);
        $this->assertFalse($user->requiresProfileSetup());
        $this->assertDatabaseHas('notifications', ['user_id' => $user->id, 'notification_type' => Notification::NOTIFICATION_TYPE_WELCOME]);
        $this->assertGuest();
        $this->get(self::LIST.'?kind=test')->assertOk()->assertSee('妖精テスト')->assertDontSee('村人一');
        $this->get(self::LIST.'?kind=regular')->assertSee('村人一')->assertDontSee('妖精テスト');
        $this->get(self::LIST.'?q=@qa_user')->assertSee('妖精テスト')->assertDontSee('村人一');
        $this->get(self::LIST.'?q=1')->assertSee('花の村')->assertDontSee('private@example.com');
        $this->post(self::LIST.'/'.$user->id.'/login')->assertRedirect('/world');
        $this->assertAuthenticatedAs($user);
    }

    public function test_retired_users_are_excluded_but_their_public_ids_remain_reserved(): void
    {
        $this->admin();
        User::findOrFail(1)->delete();
        $this->get(self::LIST)->assertSee('該当するユーザーはいません')->assertDontSee('村人一');
        $this->post(self::LIST.'/1/login')->assertNotFound();
        $this->assertGuest();
        $this->post(self::LIST, ['name' => '花子', 'text_id' => 'ONE_1'])->assertSessionHasErrors('text_id');
        $this->postJson(self::LIST, ['name' => '123', 'text_id' => 'a@b'])->assertJsonValidationErrors(['name', 'text_id']);
        $this->post(self::LIST, ['name' => '花子', 'text_id' => 'tester'])->assertRedirect();
        $this->post(self::LIST, ['name' => '花子', 'text_id' => 'tester'])->assertSessionHasErrors('text_id');
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('users', 2);
    }

    public function test_switch_and_leave_use_fresh_sessions_without_changing_remember_tokens(): void
    {
        $this->admin();
        Log::spy();
        $previous = User::create(['name' => '元の人']);
        $previous->forceFill(['remember_token' => 'previous-token'])->save();
        $this->actingAs($previous)->withSession(['login.challenge' => ['old' => true]]);
        $oldSession = session()->getId();
        $response = $this->post(self::LIST.'/1/login');
        $response->assertRedirect('/world')->assertSessionMissing('login.challenge')
            ->assertSessionHas(ManagedLogin::KEY.'.user_id', 1)->assertCookieExpired('app_auth_token');
        $this->assertNotSame($oldSession, session()->getId());
        $this->assertAuthenticatedAs(User::findOrFail(1));
        Log::shouldHaveReceived('notice')->with('settings.user.login', \Mockery::on(
            fn ($context) => $context['operator'] === 'operator' && $context['user_id'] === 1));
        $this->get('/world')->assertSee('代理ログイン中')->assertSee('村人一')->assertSee('終了して一覧へ');
        $this->get(self::LIST)->assertOk()->assertSee('ログイン中');
        $this->post('/account/withdraw', ['account' => 1, 'confirm' => 1])->assertForbidden();
        $this->get('/login/google')->assertForbidden();
        $this->post(self::LIST.'/leave')->assertRedirect(self::LIST)->assertSessionMissing(ManagedLogin::KEY);
        $this->assertGuest();
        $this->assertSame('keep-me', User::find(1)->remember_token);
        $this->assertSame('previous-token', $previous->fresh()->remember_token);
    }

    public function test_profile_setup_switch_and_ordinary_logout_end_only_this_session(): void
    {
        $this->admin();
        DB::table('users')->insert(['id' => 2, 'name' => '', 'text_id' => null]);
        $this->post(self::LIST.'/2/login')->assertRedirect('/profile/setup');
        $this->assertAuthenticatedAs(User::findOrFail(2));
        $this->post(self::LIST.'/1/login')->assertRedirect('/world');
        $this->post('/logout')->assertRedirect(self::LIST);
        $this->assertGuest();
        $this->assertSame('keep-me', User::find(1)->remember_token);
    }

    public function test_login_requires_current_csrf_token_and_persists_via_new_browser_cookie(): void
    {
        // テスト用のインメモリDBのまま、通常はテストで省略されるWebのCSRF検証も実行する。
        $this->app->instance('env', 'local');
        $this->admin();
        $key = config('session.cookie');
        $page = $this->get(self::LIST)->assertOk();
        $oldToken = session()->token();
        $this->withCookie($key, $page->getCookie($key)->getValue());
        $this->post(self::LIST.'/1/login')->assertStatus(419);
        $this->assertGuest();
        $login = $this->post(self::LIST.'/1/login', ['_token' => $oldToken])->assertRedirect('/world');
        $this->assertNotSame($oldToken, session()->token());
        $this->withCookie($key, $login->getCookie($key)->getValue());
        Auth::forgetGuards();
        $this->get('/world')->assertOk()->assertSee('代理ログイン中');
        $this->assertAuthenticatedAs(User::findOrFail(1));
        // Web画面とゲームAPIの両方で同じ本人として扱われる。本人宛の個人チャットは選べない。
        config(['sanctum.stateful' => ['localhost']]);
        $this->withHeader('Origin', 'https://localhost')->getJson('/api/chat/recipient?text_id=one_1')
            ->assertUnprocessable()->assertJsonPath('errors.text_id.0', '自分自身には送れません。');
        $this->post(self::LIST.'/1/login', ['_token' => $oldToken])->assertStatus(419);
        $leave = $this->post(self::LIST.'/leave', ['_token' => session()->token()])->assertRedirect(self::LIST);
        $this->assertGuest('web');
        // 同じテストプロセス内で直前のAPIの認証結果を再利用せず、終了後のCookieで次のリクエストを検証する。
        Auth::forgetGuards();
        Auth::shouldUse('web');
        $this->withCookie($key, $leave->getCookie($key)->getValue());
        $this->get('/world')->assertOk()->assertDontSee('代理ログイン中');
        $this->getJson('/api/chat/recipient?text_id=one_1')->assertUnauthorized();
    }

    public function test_deadline_applies_to_web_and_stateful_api_even_while_active(): void
    {
        $this->admin();
        $this->post(self::LIST.'/1/login')->assertRedirect('/world');
        $this->travel(ManagedLogin::MINUTES - 1)->minutes();
        $this->get('/world')->assertOk();
        $this->travel(1)->minutes();
        $this->get('/world')->assertRedirect(self::LIST);
        $this->assertGuest();
        $this->post(self::LIST.'/1/login')->assertRedirect('/world');
        $this->travel(ManagedLogin::MINUTES)->minutes();
        config(['sanctum.stateful' => ['localhost']]);
        $this->withHeader('Origin', 'https://localhost')->getJson('/api/initial-data')->assertUnauthorized()
            ->assertJsonPath('message', '管理画面からのログインが終了しました。');
        $this->assertGuest();
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class EmailLoginTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // 実際のメールは送らず、コードだけをテストプロセスで受け取る。
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, text_id TEXT, email TEXT, password TEXT,
            email_login_enabled_at TEXT, email_verified_at TEXT, remember_token TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT,
            active_email TEXT GENERATED ALWAYS AS (CASE WHEN deleted_at IS NULL THEN lower(email) END) UNIQUE)');
        DB::statement('CREATE TABLE notifications (id INTEGER PRIMARY KEY, user_id INTEGER, notification_type INTEGER, created_at TEXT, updated_at TEXT)');
    }

    private function issue(): array
    {
        $code = '';
        Mail::shouldReceive('send')->once()->andReturnUsing(function ($view, $data) use (&$code) {
            $code = $data['code'];
        });
        $this->post('/login/email/send', ['email' => 'Person@example.test'])->assertRedirect('/login/email?step=verify');
        $password = 'temporary-test-secret';

        return compact('password', 'code') + ['password_confirmation' => $password];
    }

    public function test_registration_login_and_wrong_code(): void
    {
        $this->get('/login/email')->assertOk();
        $input = $this->issue();
        $this->post('/login/email/verify', ['code' => '000000'] + $input)->assertSessionHasErrors('code');
        $this->assertDatabaseCount('users', 0);
        $this->post('/login/email/verify', $input)->assertRedirect('/profile/setup');
        $this->assertAuthenticated();
        auth()->logout();
        $this->post('/login/email', ['email' => 'person@example.test', 'password' => $input['password']])->assertRedirect('/profile/setup');
        $this->assertAuthenticated();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_existing_social_owner_is_reused_and_stale_code_does_not_cross_withdrawal(): void
    {
        DB::table('users')->insert(['name' => '村人', 'email' => 'person@example.test', 'password' => 'old', 'text_id' => 'a1']);
        $input = $this->issue();
        $this->post('/login/email/verify', $input)->assertRedirect('/world');
        $this->assertAuthenticatedAs(User::findOrFail(1));
        auth()->logout();
        $old = $this->issue();
        DB::table('users')->update(['deleted_at' => now()]);
        $this->post('/login/email/verify', $old)->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->post('/login/email/verify', $this->issue())->assertRedirect('/profile/setup');
        $this->assertAuthenticatedAs(User::findOrFail(2));
    }
}

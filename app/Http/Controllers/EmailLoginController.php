<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AccountIdentity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class EmailLoginController
{
    private function address(Request $request): string
    {
        $email = AccountIdentity::normalizeEmail($request->validate(['email' => 'required|string|max:254'])['email']);
        if (! $email) {
            throw ValidationException::withMessages(['email' => 'メールアドレスを確認してください。']);
        }

        return $email;
    }

    public function login(Request $request)
    {
        $email = $this->address($request);
        $password = $request->validate(['password' => 'required|string|max:72'])['password'];
        $key = 'email-login:'.hash('sha256', $email.'|'.$request->ip());
        abort_if(RateLimiter::tooManyAttempts($key, 6), 429);
        RateLimiter::hit($key, 300);
        $account = User::where('active_email', $email)->first();
        // SNS専用アカウントと未登録アドレスでも同じメッセージ・同等の照合コストにする。
        $valid = false;
        if ($account?->email_login_enabled_at && $account->email_verified_at) {
            $valid = strlen($password) <= 72 && ! str_contains($password, "\0") && Hash::check($password, $account->password);
        } else {
            Hash::make(Str::random(32));
        }
        if (! $valid) {
            return back()->withErrors(['email' => 'ログインできませんでした。メールアドレスとパスワードをご確認ください。']);
        }
        RateLimiter::clear($key);

        return $this->enter($request, $account);
    }

    public function send(Request $request)
    {
        $email = $this->address($request);
        $key = 'email-code:'.hash('sha256', $email);
        abort_if(RateLimiter::tooManyAttempts($key, 3), 429);
        RateLimiter::hit($key, 600);
        $request->session()->forget('email_setup');
        $user = User::where('active_email', $email)->first();
        $code = (string) random_int(100000, 999999);
        try {
            Mail::send('emails.login-code', compact('code'), fn ($m) => $m->to($email)->subject('Hivee パスワード設定の確認コード'));
        } catch (\Exception $error) {
            report($error);

            return back()->withErrors(['email' => '送信できませんでした。時間をおいて再度お試しください。']);
        }
        // 先にメール所有を確認する。コード発行後の退会・再登録・別端末での再設定をまたがせない。
        $request->session()->put('email_setup', [
            'email' => $email, 'owner' => $user?->id, 'version' => hash('sha256', (string) $user?->password),
            'hash' => Hash::make($code), 'expires' => now()->addMinutes(10)->timestamp, 'attempts' => 0,
        ]);

        return redirect('/login/email?step=verify');
    }

    public function verify(Request $request, AccountIdentity $identity)
    {
        $data = $request->validate(['code' => 'required|digits:6', 'password' => 'required|string|min:12|max:72|confirmed']);
        if (strlen($data['password']) > 72 || str_contains($data['password'], "\0")) {
            return back()->withErrors(['password' => 'パスワードは72バイト以内にしてください。']);
        }
        $pending = $request->session()->pull('email_setup');
        if (! $pending || $pending['expires'] <= now()->timestamp) {
            return redirect('/login/email')->withErrors(['code' => '確認コードを再送してください。']);
        }
        if (! Hash::check((string) $data['code'], $pending['hash'])) {
            if (++$pending['attempts'] < 5) {
                $request->session()->put('email_setup', $pending);

                return redirect('/login/email?step=verify')->withErrors(['code' => '確認コードが一致しません。']);
            }

            return redirect('/login/email')->withErrors(['code' => '確認コードを再送してください。']);
        }
        $password = Hash::make($data['password']);
        $player = DB::transaction(function () use ($identity, $pending, $password) {
            $active = User::where('active_email', $pending['email'])->lockForUpdate()->first();
            if ($active?->id !== $pending['owner'] || hash('sha256', (string) $active?->password) !== $pending['version']) {
                return null;
            }
            $account = $identity->resolveVerifiedEmail($pending['email']);
            $account->forceFill(['password' => $password, 'email_login_enabled_at' => now(), 'remember_token' => Str::random(60)])->save();

            return $account;
        }, 3);

        return $player ? $this->enter($request, $player) : redirect('/login/email')->withErrors(['code' => 'アカウントが変更されました。もう一度確認してください。']);
    }

    private function enter(Request $request, User $player)
    {
        $request->session()->forget(['email_setup', 'login.challenge', 'url.intended']);
        Auth::guard('web')->login($player, true);
        $request->session()->regenerate();

        return redirect($player->requiresProfileSetup() ? '/profile/setup' : '/world')->with('is_first_time', $player->wasRecentlyCreated);
    }
}

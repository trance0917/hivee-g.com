<?php

namespace App\Http\Controllers;

use App\Mails\LoginRegisterMail;
use App\Models\UserSocialAccount;
use App\Services\AccountIdentity;
use App\Services\UserService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Socialite\Facades\Socialite;

final class LoginController extends Controller
{
    public function loginCallback(Request $request, AccountIdentity $accounts)
    {
        $driver = $request->route('sns_auth_type');
        $request->session()->forget('login.challenge');
        try {
            $social = Socialite::driver($driver)->user();
            $id = trim((string) $social->getId());
            if ($id === '' || strlen($id) > 255) {
                return $this->failed();
            }
            $email = AccountIdentity::normalizeEmail($social->getEmail());
            $raw = $social->getRaw() ?? [];
            $verified = match ($driver) {
                'google' => filter_var($raw['email_verified'] ?? $raw['verified_email'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'twitter-oauth-2' => $email && AccountIdentity::normalizeEmail($raw['confirmed_email'] ?? null) === $email,
                default => false,
            };
            $identity = ['provider' => $driver, 'id' => $id, 'avatar' => $social->getAvatar(), 'email' => $verified ? $email : null];
            if ($email && ! $verified && ! UserSocialAccount::where('provider', $driver)->where('provider_id', $id)->whereHas('user')->exists()) {
                $key = 'login-proof:'.hash('sha256', $email);
                if (RateLimiter::tooManyAttempts($key, 3)) {
                    return $this->failed('確認メールの送信上限に達しました。少し時間をおいてログインしてください。');
                }
                RateLimiter::hit($key, 600);
                $code = (string) random_int(100000, 999999);
                Mail::send('emails.login-code', ['code' => $code], fn ($mail) => $mail->to($email)->subject('Hivee ログイン確認コード'));
                $identity['email'] = $email;
                $request->session()->put('login.challenge', ['identity' => $identity, 'hash' => password_hash($code, PASSWORD_DEFAULT),
                    'expires' => now()->addMinutes(10)->timestamp, 'attempts' => 0]);
                return redirect('/login/verify-email');
            }
            return $this->finish($request, $accounts, $identity);
        } catch (\Exception $exception) {
            report($exception);
            return $this->failed();
        }
    }

    public function verify(Request $request, AccountIdentity $accounts)
    {
        $challenge = $request->session()->pull('login.challenge');
        if (! $challenge || $challenge['expires'] <= now()->timestamp) {
            return $this->failed('確認コードが期限切れです。もう一度ログインしてください。');
        }
        $code = $request->input('code');
        if (! is_string($code) || ! preg_match('/^\d{6}$/D', $code) || ! password_verify($code, $challenge['hash'])) {
            if (++$challenge['attempts'] >= 5) {
                return $this->failed('もう一度SNSログインをやり直してください。');
            }
            $request->session()->put('login.challenge', $challenge);
            return redirect('/login/verify-email')->withErrors(['code' => '確認コードが一致しません。']);
        }
        return $this->finish($request, $accounts, $challenge['identity']);
    }

    private function finish(Request $request, AccountIdentity $accounts, array $identity)
    {
        $user = $accounts->social($identity['provider'], $identity['id'], $identity['email']);
        $new = $user->wasRecentlyCreated;
        if ($new) {
            if ($user->canReceiveWorldMail()) {
                try {
                    Mail::to($user->email)->queue(new LoginRegisterMail);
                } catch (\Exception $exception) {
                    report($exception);
                }
            }
            if ($identity['avatar']) {
                UserService::saveSocialAvatar($user, $identity['avatar'], $identity['provider']);
            }
        }
        Auth::guard('web')->login($user, true);
        $intended = $request->session()->pull('url.intended');
        $destination = $user->requiresProfileSetup() ? '/profile/setup' : '/world';
        if ($user->village_id && ! $user->requiresProfileSetup() && $intended !== url('/world')) {
            $destination = '/';
        }
        return redirect($destination)->with('is_first_time', $new);
    }

    private function failed(string $message = 'ログインできませんでした。もう一度お試しください。')
    {
        return redirect('/')->with('login_error', $message);
    }
}

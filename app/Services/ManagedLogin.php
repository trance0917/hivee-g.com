<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/** 設定画面のBasic認証と、管理者が一時的に使うゲームのログイン状態を分離する。 */
final class ManagedLogin
{
    public const KEY = 'managed_login';
    public const MINUTES = 30;

    public static function start(Request $request, User $user): void
    {
        $guard = Auth::guard('web');
        // 他端末のログイン保持を失効させず、以前のSNS認証途中の情報やCSRFトークンも引き継がない。
        self::clear($request, 'switch');
        $guard->login($user, false);
        $state = [
            'operator' => $request->getUser(),
            'user_id' => (int) $user->id,
            'expires_at' => now()->addMinutes(self::MINUTES)->timestamp,
        ];
        $request->session()->put(self::KEY, $state);
        $request->session()->flash('managed_switched', true);
        Log::notice('settings.user.login', $state + ['ip' => $request->ip()]);
    }

    public static function clear(Request $request, string $reason): void
    {
        if ($state = $request->session()->get(self::KEY)) {
            Log::notice('settings.user.logout', $state + ['reason' => $reason, 'ip' => $request->ip()]);
        }
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->flash('managed_switched', true);
    }
}

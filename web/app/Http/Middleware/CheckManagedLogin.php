<?php

namespace App\Http\Middleware;

use App\Services\ManagedLogin;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class CheckManagedLogin
{
    public function handle(Request $request, Closure $next): Response
    {
        // Web・Sanctumの両方で判定する。自動更新の通信で代理ログインの期限を延ばさない。
        if (!$request->hasSession() || !($state = $request->session()->get(ManagedLogin::KEY))) {
            return $next($request);
        }
        if (now()->timestamp >= $state['expires_at'] || (int) Auth::guard('web')->id() !== $state['user_id']
            || config('settings.username') !== $state['operator'] || !filled(config('settings.password'))) {
            ManagedLogin::clear($request, 'expired');
            return $request->is('api/*', 'broadcasting/*') || $request->expectsJson()
                ? response()->json(['message' => '管理画面からのログインが終了しました。'], 401)
                : redirect()->route('settings.users.index')->withoutCookie('app_auth_token');
        }
        // 本人のアカウントを消したり、別のSNS認証と混ぜたりしない。
        abort_if($request->is('account/withdraw', 'login/*'), 403, '管理画面からのログイン中は利用できません。');

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}

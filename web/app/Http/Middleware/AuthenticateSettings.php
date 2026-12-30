<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateSettings
{
    public function handle(Request $request, Closure $next): Response
    {
        $username = config('settings.username');
        $password = config('settings.password');

        // 認証情報が未設定の環境では管理画面を公開しない。
        if (! is_string($username) || $username === '' || ! is_string($password) || $password === '') {
            abort(503, '設定画面の認証情報が未設定です。');
        }

        $validUser = hash_equals($username, (string) $request->getUser());
        $validPassword = hash_equals($password, (string) $request->getPassword());
        if (! $validUser || ! $validPassword) {
            return response('認証が必要です。', 401, [
                'WWW-Authenticate' => 'Basic realm="Hivee Settings", charset="UTF-8"',
            ]);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}

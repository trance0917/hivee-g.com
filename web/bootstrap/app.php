<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
        $middleware->statefulApi();
        // セッションを開いた後、ゲームの画面・API・購読認証のどれでも代理ログインの期限を確認する。
        $middleware->web(append: [\App\Http\Middleware\CheckManagedLogin::class]);
        $middleware->api(append: [\App\Http\Middleware\CheckManagedLogin::class]);
        $middleware->appendToPriorityList(
            \Illuminate\Session\Middleware\StartSession::class,
            \App\Http\Middleware\CheckManagedLogin::class,
        );
        // 設定画面はCSRF・対象ユーザーのモデル解決より前にBasic認証を通す。
        $middleware->prependToPriorityList(
            \Illuminate\Session\Middleware\StartSession::class,
            \App\Http\Middleware\AuthenticateSettings::class,
        );
        $middleware->prependToPriorityList(
            \Illuminate\Routing\Middleware\ThrottleRequests::class,
            \App\Http\Middleware\EnsureChatAllowed::class,
        );
        $middleware->prependToPriorityList(
            \App\Http\Middleware\EnsureChatAllowed::class,
            \App\Http\Middleware\RequireProfileSetup::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

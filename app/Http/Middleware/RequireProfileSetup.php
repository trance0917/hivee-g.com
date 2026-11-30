<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireProfileSetup
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if($request->user()->requiresProfileSetup(), 409, '先にプロフィールを設定してください。');

        return $next($request);
    }
}

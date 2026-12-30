<?php

namespace App\Http\Middleware;

use App\Models\ChatBan;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureChatAllowed
{
    public function handle(Request $request, Closure $next): Response
    {
        // 茶禁中の送信には連投制限より先に残り時間を案内する。
        ChatBan::ensureCanSend($request->user());

        return $next($request);
    }
}

<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ChatMutes
{
    /** 履歴件数や既読の判定より先に NOT EXISTS で除外する。発言者が NULL の運営行は残す。 */
    public static function matchingAuthor(int $viewerId, string $authorColumn = 'chat_messages.user_id'): Builder
    {
        return DB::table('user_mutes')->where('user_id', $viewerId)
            ->whereColumn('muted_user_id', $authorColumn);
    }

    /** ミュートは受信者から送信者への片方向。送信者自身の控えには適用しない。 */
    public static function pair(int $viewerId, int $authorId): Builder
    {
        return DB::table('user_mutes')->where('user_id', $viewerId)->where('muted_user_id', $authorId);
    }
}

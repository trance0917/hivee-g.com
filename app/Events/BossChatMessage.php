<?php

namespace App\Events;

use App\Services\Bosses\BossChat;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Support\Facades\DB;

/** 討伐の本文は通常チャットに複製せず、本人限定の既存チャンネルで共有する。 */
final class BossChatMessage implements ShouldBroadcast
{
    /** @param list<int> $participants */
    public function __construct(private readonly int $messageId, private readonly array $participants) {}

    public function broadcastAs(): string
    {
        return 'boss-chat-message';
    }

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        // キュー待ち中の閉室・退会・ミュートを再確認する。複数派遣・帰還済みでも所有者ごとに1回。
        return BossChat::readableEvents()
            ->join('boss_messages as m', 'm.event_id', '=', 'b.id')->where('m.id', $this->messageId)
            ->join('boss_sorties as s', 's.event_id', '=', 'b.id')->whereIntegerInRaw('s.user_id', $this->participants)
            ->join('users as u', 'u.id', '=', 's.user_id')->whereNull('u.deleted_at')
            ->whereNotExists(DB::table('user_mutes')->whereColumn('user_id', 's.user_id')->whereColumn('muted_user_id', 'm.user_id'))
            ->distinct()->pluck('s.user_id')->map(fn ($id) => new PrivateChannel('chat.user.'.$id))->all();
    }

    public function broadcastWith(): array
    {
        // 配信待ちに討伐が終わった場合も現在の閉室期限を伝える。システム行は発言者を持たない。
        $line = BossChat::readableEvents()
            ->join('boss_messages as m', 'm.event_id', '=', 'b.id')->where('m.id', $this->messageId)
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->first(['m.id', 'm.event_id', 'm.user_id', 'm.body', 'm.sent_at', 'u.name', 'b.ended_at']);
        if (! $line) {
            return [];
        }
        $line->until = $line->ended_at === null ? null : $line->ended_at + BossChat::GRACE_SECONDS;
        unset($line->ended_at);

        return (array) $line;
    }
}

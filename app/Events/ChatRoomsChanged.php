<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Support\Facades\DB;

/** 参加先を再確認する合図だけを本人の各端末へ送る。権限は一覧・履歴・送信の各APIで判定する。 */
final class ChatRoomsChanged implements ShouldBroadcast
{
    /** @param list<int> $owners */
    private function __construct(private readonly array $owners) {}

    public static function notify(int ...$owners): void
    {
        if (! $owners) {
            return;
        }

        // 同じ人の複数の妖精をまとめ、ロールバック時は通知しない。配信障害で確定済みの操作を再実行させない。
        $event = new self(array_values(array_unique($owners)));
        DB::afterCommit(static fn () => rescue(static fn () => event($event)));
    }

    public function broadcastOn(): array
    {
        return array_map(static fn (int $id) => new PrivateChannel('chat.user.'.$id), $this->owners);
    }

    public function broadcastAs(): string
    {
        return 'chat-rooms-changed';
    }

    public function broadcastWith(): array
    {
        return [];
    }
}

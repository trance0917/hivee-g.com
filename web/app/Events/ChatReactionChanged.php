<?php

namespace App\Events;

use App\Enums\ChatMessageType;
use App\Services\Bosses\BossChat;
use App\Services\PlazaChat;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Support\Facades\DB;

/** 公開の発言を除き、キュー処理時にもその発言を読める人だけに変更を伝える。 */
final class ChatReactionChanged implements ShouldBroadcast
{
    public function __construct(
        private readonly string $source,
        private readonly int $messageId,
        private readonly int $actorId,
    ) {}

    public function broadcastAs(): string
    {
        return 'chat-reaction-changed';
    }

    /** 本文・リアクションの種類・操作した人は配信せず、端末は表示中の行だけを再集計する。 */
    public function broadcastWith(): array
    {
        return ['source' => $this->source, 'message_id' => $this->messageId];
    }

    public function broadcastOn(): array
    {
        $users = DB::table('users as u')->whereNull('u.deleted_at');
        if ($this->source === 'boss') {
            $line = DB::table('boss_messages')->where('id', $this->messageId)->whereNotNull('user_id')
                ->whereIn('event_id', BossChat::readableEvents()->select('b.id'))->first(['event_id', 'user_id']);
            if (! $line) {
                return [];
            }
            $users->whereIn('u.id', DB::table('boss_sorties')->where('event_id', $line->event_id)->select('user_id'));
        } else {
            $line = DB::table('chat_messages')->where('id', $this->messageId)->whereNull('deleted_at')
                ->first(['type', 'user_id', 'target_id', 'recipient_user_id']);
            if (! $line) {
                return [];
            }
            switch (ChatMessageType::tryFrom((int) $line->type)) {
                case ChatMessageType::Global:
                    return [new Channel('chat.global')];
                case ChatMessageType::Direct:
                    $users->whereIn('u.id', [$line->user_id, $line->recipient_user_id]);
                    break;
                case ChatMessageType::Normal:
                    if ($line->target_id !== null) {
                        return [];
                    }
                    $users->whereIn('u.id', DB::table('chat_normal_readers')->where('message_id', $this->messageId)->select('user_id'));
                    break;
                case ChatMessageType::VillageMember:
                    if (! $line->target_id) {
                        return [];
                    }
                    $users->where('u.village_id', $line->target_id);
                    break;
                case ChatMessageType::Plaza:
                    if (! $line->target_id) {
                        return [];
                    }
                    $channels = PlazaChat::audience((int) $line->target_id, $this->messageId);
                    $users->whereIntegerInRaw('u.id', array_map(static fn ($channel) => (int) substr($channel, strlen('chat.user.')), $channels));
                    break;
                default:
                    return [];
            }
        }

        // 発言者と操作した人の両方を対象に、受信側のミュート設定を再確認する。
        return $users->whereNotExists(DB::table('user_mutes')->whereColumn('user_id', 'u.id')
            ->whereIn('muted_user_id', [$line->user_id, $this->actorId]))
            ->pluck('u.id')->map(static fn ($id) => new PrivateChannel('chat.user.'.$id))->all();
    }
}

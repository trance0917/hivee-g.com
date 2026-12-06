<?php

namespace App\Events;

use App\Models\ChatMessage as ChatMessageModel;
use App\Models\User;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** 全体は公開チャンネル、DMは所有者のみ購読可能な非公開チャンネルへ配信。 */
class ChatMessage implements ShouldBroadcast
{
    use Dispatchable, SerializesModels;

    /**
     * @param array<int, string> $channels
     * 例: ['chat.global'] / ['chat.user.12', 'chat.user.34']
     */
    public function __construct(
        public ChatMessageModel $chatMessage,
        public array $channels,
    ) {}

    /** 移籍前に開いた別端末にも旧村の新着本文を送らないよう、現在の住民の個人チャンネルを使う。 */
    public static function villageAudience(iterable $villageIds): array
    {
        return User::whereIn('village_id', $villageIds)->pluck('id')
            ->map(fn ($id) => 'chat.user.'.$id)->all();
    }

    /** @return array<int, Channel> */
    public function broadcastOn(): array
    {
        return array_map(
            static fn (string $name): Channel => $name === 'chat.global'
                ? new Channel($name)
                : new PrivateChannel($name),
            array_values(array_unique($this->channels)),
        );
    }

    public function broadcastAs(): string
    {
        return 'chat-message';
    }

    /** IPアドレスやUser-Agent等の管理情報は配信しない。 */
    public function broadcastWith(): array
    {
        return $this->chatMessage->toChatPayload();
    }
}

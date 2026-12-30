<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final class ExperienceUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    public function __construct(private string $channel) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel($this->channel);
    }

    public function broadcastAs(): string
    {
        return 'experience.updated';
    }

    // 確定後に更新を通知し、受信した画面が認証済みAPIから最新値を取得する。
    public function broadcastWith(): array
    {
        return [];
    }
}

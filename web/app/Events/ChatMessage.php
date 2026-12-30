<?php

namespace App\Events;

use App\Enums\ChatMessageType;
use App\Models\ChatMessage as ChatMessageModel;
use App\Models\User;
use App\Services\PlazaChat;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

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
        // 切替前のキューに残った廃止区分や旧「滞在村」の発言は、現在の宛先へ配信しない。
        $type = ChatMessageType::tryFrom((int) $this->chatMessage->getAttributes()['type']);
        if ($type === null || ($type === ChatMessageType::Normal && $this->chatMessage->target_id !== null)) {
            return [];
        }
        $channels = array_unique($this->channels);
        if ($type === ChatMessageType::VillageMember) {
            // 発言時の候補と配信時の住民の共通部分だけに届ける。後から入った人も加えない。
            if ($this->chatMessage->target_id === null) {
                return [];
            }
            $channels = array_intersect($channels, self::villageAudience([$this->chatMessage->target_id]));
        }
        if ($type === ChatMessageType::Plaza) {
            // 旧購読や駐屯の終了・廃村・再開村をまたいだ配信を防ぐ。保存後の新規参加者も加えない。
            $villageId = $this->chatMessage->target_id;
            if ($villageId === null || $this->chatMessage->id === null) {
                return [];
            }
            $channels = array_intersect($channels, PlazaChat::audience((int) $villageId, $this->chatMessage->id));
        }
        // 個人・村・通常はキュー待ち中の変更も反映し、配信候補のミュートを一括で確認する。
        // 全体は公開のまま各端末で表示を絞る。自分の別タブには常に送信内容を届ける。
        if ($type !== ChatMessageType::Global) {
            $authorId = $this->chatMessage->user_id;
            $ids = array_map(static fn (string $channel): int => (int) substr($channel, strlen('chat.user.')), $channels);
            $muted = DB::table('user_mutes')->where('muted_user_id', $authorId)
                ->whereIntegerInRaw('user_id', array_diff($ids, [$authorId]))->pluck('user_id')
                ->map(fn ($id) => 'chat.user.'.$id)->all();
            $channels = array_diff($channels, $muted);
        }

        return array_map(
            static fn (string $name): Channel => $name === 'chat.global'
                ? new Channel($name)
                : new PrivateChannel($name),
            array_values($channels),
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

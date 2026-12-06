<?php

namespace App\Services;

use App\Enums\ChatMessageType;
use App\Events\ChatMessage as ChatMessageEvent;
use App\Models\ChatMessage;
use App\Models\User;
use App\Models\Village;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;

final class ShoutChat
{
    /** @return list<string> */
    public function channels(User $sender, string $origin, int $steps): array
    {
        $rings = $this->rings($origin, $steps);
        if ($rings === null) {
            throw ValidationException::withMessages(['origin_h3' => '現在地を確認できませんでした。']);
        }

        // H3全体で範囲を計算し、最後に登録済みの村だけを配信先にする。
        $villages = Village::query()->whereIn('hex_id', array_merge(...$rings))->pluck('id');
        if ($villages->isEmpty()) {
            throw ValidationException::withMessages(['origin_h3' => '選んだ範囲に登録済みの村がありません。']);
        }

        // 送信者の所属村が範囲外でも、本人の他のタブには投稿を届ける。
        return array_values(array_unique([...ChatMessageEvent::villageAudience($villages), 'chat.user.'.$sender->id]));
    }

    public function history(User $user, int $limit, array $withUsers): Collection
    {
        $home = $user->village_id === null ? null : $user->village()->value('hex_id');
        $rings = $home === null ? [] : Cache::remember('chat:shout-rings:v1:'.$home, now()->addDay(),
            fn () => $this->rings($home, ChatMessageType::Nearby6->radius()) ?? []);

        $history = collect();
        foreach ([ChatMessageType::Nearby3, ChatMessageType::Nearby6] as $type) {
            $messages = ChatMessage::query()->with($withUsers)
                ->where('type', $type->value)->orderByDesc('id')->limit($limit);
            $history = $history->concat((clone $messages)->where('user_id', $user->id)->get());

            if ($rings !== []) {
                // 距離は対称。所属村の周辺セルから発信元を引き、種別と発信元セルの複合索引を使う。
                $origins = array_merge(...array_slice($rings, 0, $type->radius() + 1));
                $history = $history->concat($messages
                    ->whereIn('origin_h3', $origins)->where('user_id', '!=', $user->id)->get());
            }
        }

        return $history;
    }

    /** @return list<list<string>>|null */
    private function rings(string $origin, int $steps): ?array
    {
        $result = Process::path(base_path())->timeout(3)->run([
            'node', 'resources/js/support/chat-shout-rings.mjs', $origin, (string) $steps,
        ])->throw();

        return json_decode($result->output(), true, 512, JSON_THROW_ON_ERROR);
    }
}

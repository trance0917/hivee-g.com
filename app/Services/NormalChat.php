<?php

namespace App\Services;

use App\Enums\ChatMessageType;
use App\Models\ChatMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;

final class NormalChat
{
    // 画面側は45秒ごとに測位する。ページ終了時の解除が届かなくても古いマスへ配信しない。
    private const LIFETIME = 75;

    public function locate(User $user, string $id, string $cell): void
    {
        $this->cells($cell);
        DB::table('chat_locations')->upsert([[
            'user_id' => $user->id, 'location_id' => $id, 'cell' => $cell,
            'expires_at' => now()->addSeconds(self::LIFETIME),
        ]], ['user_id'], ['location_id', 'cell', 'expires_at']);
    }

    public function leave(User $user, string $id): void
    {
        // 画面切替前の遅い解除で別タブや再開後の登録を消さない。
        DB::table('chat_locations')->where('user_id', $user->id)->where('location_id', $id)->delete();
    }

    /** 村や妖精の駐屯地は参照しない。送信と同じトランザクションで対象者を一度だけ確定する。 */
    public function audience(User $sender, string $locationId): array
    {
        // 期限の境界でも送受信で同じ時点を使い、送信済みの本人が履歴から漏れないようにする。
        $at = now();
        $cell = DB::table('chat_locations')->where('user_id', $sender->id)
            ->where('location_id', $locationId)->where('expires_at', '>', $at)
            ->lockForUpdate()->value('cell');
        if (! $cell) {
            throw ValidationException::withMessages(['location_id' => '現在地の有効期限が切れました。もう一度測位してください。']);
        }

        // 送信者の別タブにも投稿を届ける。ミュートは履歴と配信の各時点で適用する。
        $nearby = User::query()->join('chat_locations as l', 'l.user_id', '=', 'users.id')
            ->where('users.id', '<>', $sender->id)
            ->whereIn('l.cell', $this->cells($cell))->where('l.expires_at', '>', $at)
            ->pluck('users.id')->all();

        return [$sender->id, ...$nearby];
    }

    public function recordReaders(int $messageId, array $ids): void
    {
        // 本文やマスを人数分保存せず、閲覧者IDだけをまとめて保存する。
        foreach (array_chunk($ids, 500) as $chunk) {
            DB::table('chat_normal_readers')->insert(array_map(
                fn ($id) => ['user_id' => $id, 'message_id' => $messageId], $chunk
            ));
        }
    }

    /** 移動後の履歴と通報には同じ閲覧者を使う。後から来た人や旧形式の発言は対象外。 */
    public function readableBy(Builder $messages, int $userId): Builder
    {
        return $messages->select('chat_messages.*')
            ->join('chat_normal_readers as r', 'r.message_id', '=', 'chat_messages.id')
            ->where('r.user_id', $userId)->where('chat_messages.type', ChatMessageType::Normal->value);
    }

    /** @return list<string> */
    private function cells(string $cell): array
    {
        // 地形だけで決まる範囲を共有し、更新のたびにNode.jsを起動しない。
        return Cache::remember('chat:disk5:'.$cell, now()->addDay(), static function () use ($cell) {
            $result = Process::path(base_path())->timeout(3)->run([
                'node', 'resources/js/support/normal-chat-cells.mjs', $cell,
            ])->throw();
            $cells = json_decode($result->output(), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($cells) || ! in_array($cell, $cells, true)) {
                throw ValidationException::withMessages(['cell' => '現在地のマスを確認できませんでした。']);
            }

            return $cells;
        });
    }
}

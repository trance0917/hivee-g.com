<?php

namespace App\Services\Bosses;

use App\Events\BossChatMessage;
use App\Services\ChatMutes;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** 参加単位は出現とユーザー。途中帰還・再派遣でも部屋と履歴を分けない。 */
final class BossChat
{
    public const GRACE_SECONDS = 6 * 3600;

    private static function participated(int $userId): Builder
    {
        return DB::table('boss_sorties')->where('user_id', $userId)->select('event_id');
    }

    /** 戦闘の集計待ちも部屋名は残す。本文の取得・配信は次回時刻か終了時刻が確定してから再開する。 */
    public static function rooms(int $userId): array
    {
        $cutoff = now()->timestamp - self::GRACE_SECONDS;

        return ActiveBosses::locations()->whereIn('b.id', self::participated($userId))
            ->where(fn ($q) => $q->whereNull('b.ended_at')->orWhere('b.ended_at', '>', $cutoff))
            ->addSelect(['b.next_at', 'b.ended_at'])->orderByDesc('b.starts_at')->orderByDesc('b.id')
            ->get()->map(fn ($e) => ActiveBosses::pin($e) + [
                'starts_at' => $e->starts_at, 'ends_at' => $e->ends_at, 'next' => $e->next_at,
                'until' => $e->ended_at === null ? null : $e->ended_at + self::GRACE_SECONDS,
            ])->all();
    }

    /** 個人の履歴・通報では本人の参加記録を、配信では宛先全員の参加記録を別途照合する。 */
    public static function readableEvents(?int $userId = null): Builder
    {
        $now = now()->timestamp;

        return DB::table('boss_events as b')
            ->when($userId !== null, fn ($q) => $q->whereIn('b.id', self::participated($userId)))
            ->where(fn ($q) => $q->where('b.ended_at', '>', $now - self::GRACE_SECONDS)
                ->orWhere(fn ($open) => $open->whereNull('b.ended_at')->where('b.next_at', '>', $now)));
    }

    /** 個別の部屋と「すべて」でミュート・参加資格・閉室期限の判定を揃える。 */
    public static function messages(int $userId): Builder
    {
        return DB::table('boss_messages as m')->leftJoin('users as u', 'm.user_id', '=', 'u.id')
            ->whereIn('m.event_id', self::readableEvents($userId)->select('b.id'))
            ->whereNotExists(ChatMutes::matchingAuthor($userId, 'm.user_id'));
    }

    public static function latest(int $userId, array $hidden = []): array
    {
        // 対象の全開催から一度に直近50件だけを取り、既存の個別履歴と同じく古い順で返す。
        return self::messages($userId)->whereNotIn('m.event_id', $hidden)->orderByDesc('m.id')->limit(50)
            ->get(['m.id', 'm.event_id', 'm.user_id', 'm.body', 'm.sent_at', 'u.name'])
            ->reverse()->values()->all();
    }

    /** 発言・閉室案内とも、保存に成功した行のIDを再接続時や再配信時の重複排除にも使う。 */
    public static function record(int $eventId, int $sentAt, string $body, ?int $authorId = null): void
    {
        $id = DB::table('boss_messages')->insertGetId([
            'event_id' => $eventId, 'user_id' => $authorId, 'body' => $body, 'sent_at' => $sentAt,
        ]);

        // ロールバックした戦闘や発言は流さない。キュー障害で保存済みの処理を再実行させず、履歴から補完する。
        DB::afterCommit(static fn () => rescue(static function () use ($id, $eventId) {
            $participants = DB::table('boss_sorties')->where('event_id', $eventId)->distinct()->pluck('user_id')->all();
            if ($participants) {
                event(new BossChatMessage($id, $participants));
            }
        }));
    }
}

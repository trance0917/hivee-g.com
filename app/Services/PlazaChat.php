<?php

namespace App\Services;

use App\Enums\ChatMessageType;
use App\Models\ChatMessage;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** 交流広場だけに使う参加資格。村民限定のチャットや奉納先には影響させない。 */
final class PlazaChat
{
    /** @return list<int> */
    public static function stationOwners(int $centerId, bool $disbanding = false): array
    {
        // 開村・廃村では移動していない周囲の妖精にも影響する。ここは再取得の通知先だけで、権限は stations() で検証する。
        $owners = DB::table('characters')->whereNotNull('specialty')->whereNull('destination_village_id')
            ->whereNull('boss_sortie_id')->where(fn ($q) => $q->whereNull('harvest_expedition_id')->orWhereNotNull('stationed_at'))
            ->whereIn('village_id', DB::table('villages')->where('center_village_id', $centerId)->select('id'));
        if ($disbanding) {
            // 廃村で中心への移動が取り消されると、元の駐屯先の広場が復活する。
            $owners->orWhere('destination_village_id', $centerId);
        }

        return $owners->distinct()->pluck('user_id')->all();
    }

    /** @return list<array{village_id:int,name:string,stationed_count:int,is_home:bool}> */
    public static function rooms(int $userId): array
    {
        // 一つの村に複数の妖精がいる場合も、所属と駐屯が重なる場合も、部屋は一つ。
        return self::memberships(userId: $userId)
            ->groupBy('v.id', 'v.name')
            ->selectRaw('v.id, v.name, MAX(m.home) AS is_home, COUNT(*) - SUM(m.home) AS stationed_count')
            ->orderByDesc('is_home')->orderBy('v.id')->get()
            ->map(static fn ($room) => [
                'village_id' => (int) $room->id,
                'name' => $room->name ?? '名前未設定の村',
                'stationed_count' => (int) $room->stationed_count,
                'is_home' => (bool) $room->is_home,
            ])->all();
    }

    /** 履歴・通報の照合には、一覧を開いた時点のIDやクライアントの申告を使わない。 */
    public static function readableIds(int $userId): Builder
    {
        return self::memberships(userId: $userId)->select('v.id');
    }

    /** @return list<string> */
    public static function audience(int $villageId, ?int $messageId = null): array
    {
        // 保存時・配信時とも、村の公開チャンネルを作らず所有者単位に絞る。
        $members = self::memberships(villageId: $villageId);
        if ($messageId !== null) {
            // 配信時は発言の存在も同じSQL内で確認し、廃村・初期化後に再利用された中心を除く。
            $members->whereExists(ChatMessage::whereKey($messageId)->where('type', ChatMessageType::Plaza->value)
                ->where('target_id', $villageId)->select('id'));
        }

        return $members->distinct()->pluck('m.user_id')
            ->map(static fn ($id) => 'chat.user.'.$id)->all();
    }

    /** 所有者行の排他ロック取得後、移動・遠征開始・廃村と競合しないよう送信先も確認する。 */
    public static function ensureCanSend(User $sender, int $villageId): void
    {
        if ($sender->village_id === null
            || ! self::centers()->where('v.id', $villageId)->sharedLock()->first(['v.id'])
            || ($sender->village_id !== $villageId && ! self::stations()
                ->where('c.user_id', $sender->id)->where('cell.center_village_id', $villageId)
                ->sharedLock()->first(['c.id']))) {
            throw ValidationException::withMessages(['village_id' => '現在この村の交流広場には参加できません。']);
        }
    }

    private static function centers(): Builder
    {
        // 廃村処理待ちの中心は、地図と同様に期限の時点で閉じる。
        return DB::table('villages as v')->whereColumn('v.center_village_id', 'v.id')
            ->where(fn ($q) => $q->whereNull('v.disbands_at')->orWhere('v.disbands_at', '>', now()));
    }

    private static function stations(): Builder
    {
        // Village::stationedCharacters と同じく、収穫の出発待ちは含み、遠征出発後や移動中は除外。
        // 未作成枠・喪失した拠点・空き地を除き、周囲のマスもその村の中心にまとめる。
        return DB::table('characters as c')->join('villages as cell', 'cell.id', '=', 'c.village_id')
            ->whereNotNull('cell.center_village_id')->whereNotNull('c.specialty')
            ->where('c.station_lost', false)->whereNull('c.destination_village_id')->whereNull('c.boss_sortie_id')
            ->where(fn ($q) => $q->whereNull('c.harvest_expedition_id')->orWhereNotNull('c.stationed_at'));
    }

    private static function memberships(?int $userId = null, ?int $villageId = null): Builder
    {
        // 履歴は本人の所有分、配信は対象村の分に各枝で絞り、全員分の組み合わせを作らない。
        $residents = DB::table('users as u')->selectRaw('u.id AS user_id, u.village_id, 1 AS home');
        $visitors = self::stations()->join('users as u', 'u.id', '=', 'c.user_id')
            ->selectRaw('u.id AS user_id, cell.center_village_id AS village_id, 0 AS home');
        foreach ([$residents, $visitors] as $query) {
            $query->whereNull('u.deleted_at')->whereNotNull('u.village_id');
            if ($userId !== null) {
                $query->where('u.id', $userId);
            }
        }
        if ($villageId !== null) {
            $residents->where('u.village_id', $villageId);
            $visitors->where('cell.center_village_id', $villageId);
        }

        return self::centers()->joinSub($residents->unionAll($visitors), 'm', 'm.village_id', '=', 'v.id');
    }
}

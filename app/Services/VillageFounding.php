<?php

namespace App\Services;

use App\Events\ChatRoomsChanged;
use App\Models\Terrain;
use App\Models\User;
use App\Models\Village;
use App\Models\VillageNeighbor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** 初回の地図には入村先と開村候補を同時に返す。実際の土地の確保は確定操作だけで行う。 */
final class VillageFounding
{
    /** @param Builder<Village> $visible */
    public static function selection(Builder $visible, bool $dynamic = false): Collection
    {
        // Village のアクセサを通らない候補一覧も、中心・隣接地・既存の入村先に同じ固定制限を適用する。
        $excluded = Terrain::NO_SETTLEMENT;
        $slots = implode(',', array_fill(0, count($excluded), '?'));
        // 表示範囲で絞るのは中心候補だけ。画面の外側にある隣接地や既存村の中心も判定する。
        // 隣接表は (hex_id, neighbor_hex_id) が一意。未登録・禁止・占有済みが1つでもあれば不可。
        $ring = DB::table('village_neighbors as edge')
            ->leftJoin('villages as land', 'land.hex_id', '=', 'edge.neighbor_hex_id')
            ->leftJoin('terrains as kind', 'kind.code', '=', 'land.terrain_code')
            ->whereColumn('edge.hex_id', 'v.hex_id')
            ->selectRaw('COUNT(*) = 6 AND SUM(CASE WHEN edge.hex_id <> edge.neighbor_hex_id
                AND kind.code IS NOT NULL AND kind.code NOT IN ('.$slots.') AND land.center_village_id IS NULL
                AND COALESCE(land.is_territory_eligible, kind.is_territory_eligible) = 1
                THEN 1 ELSE 0 END) = 6', $excluded);

        $choices = DB::query()->fromSub($visible, 'v')
            ->join('terrains as t', 't.code', '=', 'v.terrain_code')
            ->leftJoin('villages as center', 'center.id', '=', 'v.center_village_id')
            ->leftJoin('terrains as home', 'home.code', '=', 'center.terrain_code')
            ->select($dynamic ? ['v.hex_id', 'v.name', 'v.level', 'v.center_village_id']
                : ['v.id', 'v.hex_id', 'v.name', 'v.terrain_code', 'v.level', 'v.center_village_id',
                't.name as terrain_name', 't.color as terrain_color'])
            // 入村不可の旧村があれば、所属済みの周辺を含めて選択対象から外す。
            ->selectRaw('CASE WHEN center.center_village_id = center.id AND COALESCE(center.is_developable, home.is_developable) = 1
                AND home.code NOT IN ('.$slots.')
                AND (center.disbands_at IS NULL OR center.disbands_at > ?)
                THEN center.hex_id END AS center_hex_id', [...$excluded, now()])
            ->selectRaw('CASE WHEN t.code IN ('.$slots.') THEN 0 ELSE COALESCE(v.is_developable, t.is_developable, 0) END as center_allowed', $excluded)
            ->selectSub($ring, 'ring_available');

        if ($dynamic) {
            // 新規候補になり得ない空き地では6マスの照合を省く。未掲載のマスは開村不可として扱う。
            return $choices->where(function ($q) use ($excluded) {
                $q->whereNotNull('v.center_village_id')->orWhereNotNull('v.name')->orWhere('v.level', '<>', 1)
                    ->orWhere(fn ($land) => $land->whereNotIn('t.code', $excluded)
                        ->whereRaw('COALESCE(v.is_developable, t.is_developable, 0) = 1'));
            })->get()->map(fn ($cell) => array_filter([
                'hex_id' => $cell->hex_id, 'name' => $cell->name,
                'level' => (int) $cell->level === 1 ? null : (int) $cell->level,
                'center_hex_id' => $cell->center_hex_id,
                'can_found' => $cell->center_village_id === null && $cell->center_allowed && $cell->ring_available,
            ], fn ($value) => $value !== null && $value !== false && $value !== ''))
                ->filter(fn ($cell) => count($cell) > 1)->values();
        }

        return $choices->get()->map(fn ($cell) => [
                'hex_id' => $cell->hex_id,
                'terrain_code' => $cell->terrain_code,
                'terrain_name' => $cell->terrain_name,
                'terrain_color' => $cell->terrain_color,
                'name' => $cell->name ?? '',
                'level' => (int) $cell->level,
                'is_developable' => $cell->center_hex_id === $cell->hex_id,
                'has_village_items' => false,
                'center_hex_id' => $cell->center_hex_id,
                'can_found' => $cell->center_village_id === null && $cell->center_allowed && $cell->ring_available,
            ]);
    }

    /** 周囲の土地をタップしても、村の名前・村長・入村先は全て中心に合わせる。 */
    public static function preview(Village $cell): array
    {
        if ($cell->center_village_id === null) {
            [$center, $outer] = self::claimableLand($cell, false);

            return [
                'kind' => 'found',
                'hex_id' => $center->hex_id,
                'name' => $center->display_name,
                'terrain_name' => $center->terrain->name,
                'residents_count' => 0,
                'level' => $center->level,
                'mayor_name' => null,
                'founded_at' => null,
                'disbands_at' => null,
                'cells' => [$center->hex_id, ...$outer->pluck('hex_id')->all()],
                'bonus_terrains' => VillageTerritory::bonuses($outer->pluck('terrain_code')),
                'version' => self::version($center, $outer),
            ];
        }

        $center = Village::withCount('residents')->with('terrain')->findOrFail($cell->center_village_id);
        abort_unless($center->allowsInitialMembership(), 422, 'この村は入村できません');

        return [
            'kind' => 'join',
            'hex_id' => $center->hex_id,
            'name' => $center->display_name,
            'terrain_name' => $center->terrain->name,
            'residents_count' => $center->residents_count,
            'level' => $center->level,
        ] + VillageTerritory::details($center);
    }

    public static function found(User $actor, Village $cell, string $version): void
    {
        DB::transaction(function () use ($actor, $cell, $version): void {
            // 入村・移籍と同じ順に本人を先にロックし、別のタブからの操作でも所属を1つに保つ。
            $user = User::lockForUpdate()->findOrFail($actor->id);
            if ($user->village_id === $cell->id) {
                // 同じ開村の再送では、命名待ちや開村日時を巻き戻さない。
                abort_unless(Village::whereKey($cell->id)->where('mayor_user_id', $user->id)->exists(),
                    409, 'すでにこの村に入村しています。');

                return;
            }
            abort_if($user->village_id !== null, 409, 'すでに別の村に所属しています。');

            $at = now();
            $center = self::claim($user, $cell, $version, $at);

            // 初入村者の命名権も、土地の確保・村長決定と同じトランザクションで確定。
            $user->enterVillage($center, $at);
            $user->save();
            // 初めて村を作った本人にも、通常の入村と同じく所属確定を知らせる。
            ChatRoomsChanged::notify($user->id);
        }, 3);
    }

    /** 初回入村と移籍で同じ土地を確保する。呼出側の取引で本人をロックし、所属も一緒に確定する。 */
    public static function claim(User $user, Village $cell, string $version, Carbon $at): Village
    {
        [$center, $outer] = self::claimableLand($cell, true);
        abort_unless(hash_equals(self::version($center, $outer), $version), 409,
            '土地の構成が変わりました。もう一度ボーナスを確認してください。');

        // 1マスにつき所属先は1つ。重なる土地が1つでも他村に確保済みなら取引全体を取り消す。
        $updated = Village::whereKey($outer->modelKeys())->whereNull('center_village_id')
            ->update(['center_village_id' => $center->id]);
        abort_unless($updated === 6, 409, 'この土地には別の村ができました。地図で選び直してください。');
        $center->center_village_id = $center->id;
        $center->mayor_user_id = $user->id;
        $center->founded_at = $at;
        $center->save();
        // 空き地に駐屯していた他の所有者にも広場が増える。開村者本人は入村・移籍側で通知する。
        ChatRoomsChanged::notify(...array_diff(PlazaChat::stationOwners($center->id), [$user->id]));

        return $center;
    }

    /** @return array{Village, \Illuminate\Database\Eloquent\Collection<int, Village>} */
    private static function claimableLand(Village $cell, bool $lock): array
    {
        // 送信された周囲マスやボーナスを使わず、移動・遠征と同じ登録済み隣接表を読み直す。
        $neighbors = VillageNeighbor::where('hex_id', $cell->hex_id)
            ->when($lock, fn ($query) => $query->sharedLock())
            ->pluck('neighbor_hex_id');
        abort_unless($neighbors->count() === 6 && ! $neighbors->containsStrict($cell->hex_id),
            422, '周囲6マスがそろっていません。');

        // 異なる中心から同じ土地を狙った場合も、7行を主キー順で確保してから地形を読み直す。
        $ids = Village::whereIn('hex_id', $neighbors)->pluck('id')->push($cell->id);
        $land = Village::whereKey($ids->all())->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->with(['terrain' => fn ($query) => $query->orderBy('code')->when($lock, fn ($q) => $q->sharedLock())])
            ->get()->keyBy('id');
        $center = $land->get($cell->id);
        abort_unless($center && $center->hex_id === $cell->hex_id && $land->count() === 7,
            422, '周囲6マスがそろっていません。');
        abort_if($land->contains(fn (Village $v) => $v->center_village_id !== null), 409,
            'この土地には別の村ができました。地図で選び直してください。');
        abort_unless($center->terrain && $center->is_developable === true, 422, 'このマスは村の中心にできません。');
        $outer = $land->except([$center->id]);
        abort_if($outer->contains(fn (Village $v) => ! $v->terrain || $v->is_territory_eligible !== true),
            422, '周囲に村の土地にできない地形が含まれています。');

        return [$center, $outer];
    }

    private static function version(Village $center, Collection $outer): string
    {
        // 中心を含め、確認後に差し替えられた地形や隣接地を検出する。権限や可否は別に再検証する。
        $codes = $outer->pluck('terrain_code', 'hex_id')->all();

        return hash('sha256', serialize([$center->hex_id, $center->terrain_code, $codes]));
    }
}

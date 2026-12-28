<?php

namespace App\Services;

use App\Models\User;
use App\Models\Village;
use Illuminate\Support\Facades\DB;

/** 中心は所属の単位。周辺は個別の狩場・駐屯条件を保ち、所属村の地形ボーナスを決める。 */
final class VillageTerritory
{
    private const PERCENT_PER_CELL = 5;

    /** 往復・複数の出発地で共用する。所属村の中心を除き、一度の照会で地形ごとの倍率を決める。 */
    public static function movementBonuses(?int $centerId): array
    {
        if ($centerId === null) {
            return [];
        }

        return DB::table('villages')->where('center_village_id', $centerId)->where('id', '<>', $centerId)
            ->pluck('terrain_code')->countBy()
            ->map(static fn (int $count) => min(6, $count) * self::PERCENT_PER_CELL)->all();
    }

    /** 収穫先が自村の領域外でも、地形が一致すれば同じ倍率を使う。 */
    public static function bonusPercent(?int $centerId, string $terrainCode): int
    {
        if ($centerId === null) {
            return 0;
        }

        return self::PERCENT_PER_CELL * DB::table('villages')
            ->where('center_village_id', $centerId)->where('id', '<>', $centerId)
            ->where('terrain_code', $terrainCode)->count();
    }

    /** 開村プレビューと村詳細に同じ順序・表示名・相対増加率を返す。中心の地形は渡さない。 */
    public static function bonuses(iterable $outerTerrainCodes): array
    {
        $counts = collect($outerTerrainCodes)->countBy();
        if ($counts->isEmpty()) {
            return [];
        }

        return DB::table('terrains')->whereIn('code', $counts->keys()->all())->orderBy('code')
            ->get(['code', 'name'])->map(static function ($terrain) use ($counts): array {
                $count = $counts[$terrain->code];

                return [
                    'code' => $terrain->code, 'name' => $terrain->name, 'count' => $count,
                    'percent' => $count * self::PERCENT_PER_CELL,
                ];
            })->all();
    }

    /** 周辺マスでも狩場のIDは変えず、村の情報だけを中心から読む。 */
    public static function details(Village $cell, ?int $viewerVillageId = null): array
    {
        $center = $cell->center_village_id === $cell->id ? $cell
            : ($cell->center_village_id ? Village::find($cell->center_village_id) : null);
        if (! $center) {
            return ['center_hex_id' => null, 'center_name' => null, 'mayor_name' => null, 'mayor_user_id' => null,
                'recruitment_message' => null, 'recruitment_updated_at' => null,
                'founded_at' => null, 'disbands_at' => null, 'bonus_terrains' => [], 'cells' => []];
        }

        $outer = DB::table('villages')->where('center_village_id', $center->id)
            ->where('id', '<>', $center->id)->orderBy('id')->get(['hex_id', 'terrain_code']);
        // 移籍・退会したユーザーを村長として誤表示しない。村民手帳も同じ在籍確認済みの人に紐付ける。
        $mayor = $center->mayor_user_id
            ? User::whereKey($center->mayor_user_id)->where('village_id', $center->id)->first(['id', 'name'])
            : null;

        return [
            'center_hex_id' => $center->hex_id, 'center_name' => $center->display_name,
            'mayor_name' => $mayor?->name, 'mayor_user_id' => $mayor?->id, 'founded_at' => $center->founded_at?->toISOString(),
            // 村の周辺から選択した人にも、その村の中心に登録した募集文を見せる。
            ...$center->recruitmentDetails(),
            // 駐屯や入村・移籍の確認だけでは、村民向けの方針を読めない。
            ...($viewerVillageId === $center->id ? $center->policyDetails() : []),
            // 周囲のマスから開いた場合も同じ廃村予定日時を示す。
            'disbands_at' => $center->disbands_at?->toISOString(),
            'bonus_terrains' => self::bonuses($outer->pluck('terrain_code')),
            'cells' => [$center->hex_id, ...$outer->pluck('hex_id')->all()],
        ];
    }
}

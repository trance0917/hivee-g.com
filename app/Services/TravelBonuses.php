<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** 経路探索1回分の本人と所属村の情報。候補ごと・通過マスごとのDB照会は行わない。 */
final readonly class TravelBonuses
{
    public const MAX_BPS = 8000;

    private function __construct(public array $terrainPercents, private array $masteries) {}

    public static function forOwner(int $user, ?int $home): self
    {
        // 複合主キーの先頭で絞り、本人・所属村が実際に育てた狩場だけを取得する。
        $targets = DB::table('user_hunting_masteries')->where('user_id', $user)
            ->pluck('mastery_bps', 'target_id')->all();
        if ($home !== null) {
            $tree = DB::table('village_hunting_masteries')->where('home_id', $home)->pluck('mastery_bps', 'target_id');
            foreach ($tree as $id => $bps) {
                $targets[$id] = ($targets[$id] ?? 0) + $bps;
            }
        }

        return new self(VillageTerritory::movementBonuses($home), $targets);
    }

    // 地形は同種のマスで共有する。理解度は同じ地形でも進入先ごとに異なる。
    public function at(int $target, string $terrain): int
    {
        return self::reduction($this->terrainPercents[$terrain] ?? 0, $this->masteries[$target] ?? 0);
    }

    public static function reduction(int $terrainPercent, int $masteryBps): int
    {
        return min(self::MAX_BPS, $terrainPercent * 100 + $masteryBps);
    }
}

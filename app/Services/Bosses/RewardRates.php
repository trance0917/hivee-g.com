<?php

namespace App\Services\Bosses;

use App\Services\TerrainDropBonus;

final class RewardRates
{
    public const TOTAL = 1000;

    // 開催データは従来どおり百分率。合計判定と抽選では0.1%を1口として整数で扱う。
    public static function weights(array $rates): array
    {
        return array_map(static fn ($rate) => (int) round((float) $rate * 10), $rates);
    }

    /** 参加・貢献・討伐確定の各列で、ノーマルの先頭枠からのみ増分を差し引く。 */
    public static function forParticipant(array $pools, int $terrainBonus): array
    {
        return array_map(static fn (array $rates) => TerrainDropBonus::apply(self::weights($rates), $terrainBonus, 0), $pools);
    }

    public static function indexForRoll(array $weights, int $roll): int
    {
        foreach ($weights as $index => $weight) {
            if (($roll -= $weight) <= 0) {
                return $index;
            }
        }

        // 不正な開催設定で報酬を欠いたまま精算を確定させない。
        throw new \LogicException('討伐報酬の提供割合が不足しています。');
    }
}

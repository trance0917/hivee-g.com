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

    // 従来の開催も含め、参加列の長さが参加貢献ドロップと討伐ドロップの境界。
    public static function groups(array $rules): array
    {
        $size = count($rules['rates'][0]);

        return [array_slice($rules['loot'], 0, $size), array_slice($rules['loot'], $size)];
    }

    public static function dropIds(array $rules): array
    {
        return array_map(static fn ($items) => array_column($items, 'id'), self::groups($rules));
    }

    // 参加・貢献は同じ品目順だが、補正の原資となるノーマルの合計は列ごとに異なる。
    public static function forParticipant(array $rules, int $terrainBonus): array
    {
        $groups = self::groups($rules);
        $pools = [];
        foreach ($rules['rates'] as $pool => $rates) {
            $items = $groups[$pool === 2 ? 1 : 0];
            $weights = self::weights($rates);
            $normal = array_keys(array_column($items, 'rarity'), 'normal', true);
            $pools[] = TerrainDropBonus::apply($weights, $terrainBonus, $normal);
        }

        return $pools;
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

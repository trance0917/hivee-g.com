<?php

namespace App\Services;

use Illuminate\Support\Collection;

final class ExpeditionRules
{
    public const EXPERIENCE = ['normal' => 30, 'rare' => 60, 'super_rare' => 90, 'epic' => 150];

    public static function seconds(int $base, int $level, float $equipment, int $hunters = 0): int
    {
        return (int) ceil($base * 100 / max(1, 100 + max(0, $level - 1) * 0.5 + $equipment + 5 * $hunters));
    }

    /** 参加候補の見積もりと出発確定で同じ編成ルールを使用する。 */
    public static function partySeconds(int $base, Collection $party): int
    {
        return self::seconds($base, $party->max('level'), $party->max('speed'), $party->where('specialty', 1)->count());
    }

    public static function party(Collection $members): Collection
    {
        return $members->map(fn ($m) => ['level' => $m->level, 'specialty' => $m->specialty,
            'speed' => self::speed(collect($m->equipment))]);
    }

    public static function speed(Collection $effects): float
    {
        return (float) $effects->where('stat_code', 'move_speed')->where('operation', 'percent')->sum('value');
    }

    public static function draws(int $level, int $bells): int
    {
        $chance = $level * 5;

        return 1 + $bells + intdiv($chance, 100) + (random_int(1, 100) <= $chance % 100 ? 1 : 0);
    }

    public static function experience(int $base, int $level, array $levels, float $nectar): int
    {
        $difference = max(min(20, max($levels) - $level), min(10, ($level - min($levels)) / 2));

        $partyHalfPercent = (int) round(2 * (100 + 15 * (count($levels) - 1) + $difference));
        return intdiv($base * $partyHalfPercent * (int) round($nectar * 6), 120000);
    }
}

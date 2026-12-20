<?php

namespace App\Services;

use App\Enums\CharacterSpecialty;
use Illuminate\Support\Collection;

final class ExpeditionRules
{
    public const EXPERIENCE = ['normal' => 30, 'rare' => 60, 'super_rare' => 90, 'epic' => 150];

    /** 紋章と同じ10レベル区切り。収穫遠征の系統効果は各妖精のLvから決める。 */
    public static function specialtyBonus(int $level): int
    {
        return 5 * min(5, 1 + intdiv(max(1, $level) - 1, 10));
    }

    /** 候補の配列と出発時の参加記録のどちらでも、該当する妖精の効果だけを合計する。 */
    public static function partyBonus(Collection $party, CharacterSpecialty $specialty): int
    {
        return $party->where('specialty', $specialty->value)->pluck('level')->sum(self::specialtyBonus(...));
    }

    // 駐屯地の移動とボス派遣は従来通り、狩猟の速度補正を付けない。
    public static function seconds(int $base, int $level, float $equipment, int $huntingBonus = 0): int
    {
        return (int) ceil($base * 100 / max(1, 100 + max(0, $level - 1) * 0.5 + $equipment + $huntingBonus));
    }

    /** 参加候補の見積もりと出発確定で同じ編成ルールを使用する。 */
    public static function partySeconds(int $base, Collection $party): int
    {
        return self::seconds($base, $party->max('level'), $party->max('speed'), self::partyBonus($party, CharacterSpecialty::Hunting));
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

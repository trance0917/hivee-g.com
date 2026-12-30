<?php

namespace App\Services\Bosses;

use App\Models\Character;
use App\Services\WeaponEffects;
use Illuminate\Support\Collection;

final class FairyHealth
{
    public static function max(Character $f, ?Collection $effects = null, int $dew = 0): int
    {
        $armor = (int) ($effects ?? WeaponEffects::active($f))->where('stat_code', 'boss_hp_pct')->sum('value');

        return intdiv((90 + 10 * $f->level) * (100 + $armor) * (100 + $dew), 10000);
    }

    // 1分未満の余りとHPの端数を読み出し回数に依存させない。
    public static function units(Character $f, ?int $home, int $at, int $max): int
    {
        $mins = $f->hp_since === null ? 0 : intdiv(max(0, $at - $f->hp_since), 60);

        return min($max * 100, ($f->hp_units ?? $max * 100) + $mins * $max * ($f->village_id === $home ? 3 : 1));
    }

    public static function pause(Character $f, ?int $home, int $at): void
    {
        if ($f->hp_units !== null) {
            $f->hp_units = self::units($f, $home, $at, self::max($f));
            $f->hp_since = null;
        }
    }

    public static function resume(Character $f, int $at): void
    {
        if ($f->hp_units !== null) {
            $f->hp_since = $at;
        }
    }
}

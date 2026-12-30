<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Process;

final class FairyRange
{
    /** 駐屯は5レベル、狩場は3レベルごとに、通常の成長にもう1マス加算する。討伐は距離上限なし。 */
    public static function limit(int $level, Collection $effects, bool $hunt, int $treeLevel = 0): int
    {
        // 所属村の精霊樹は狩場の基礎範囲だけを拡張。駐屯先の村のLvは使わない。
        $treeBonus = $hunt ? intdiv($treeLevel, 5) : 0;
        return WeaponEffects::count($effects, $hunt ? 'hunting_range' : 'station_range',
            2 + $level + intdiv($level, $hunt ? 3 : 5) + $treeBonus);
    }

    /** 通行可否・経路コスト・未登録のマスに左右されない、H3の中心間の距離。 */
    public static function distances(string $origin, array $targets): array
    {
        $from = self::coordinates($origin);
        $result = $external = [];
        foreach ($targets as $hex) {
            if ($origin === $hex) {
                $result[$hex] = 0;
                continue;
            }
            $to = self::coordinates($hex);
            if (!$from || !$to || $from[0] !== $to[0]) {
                // 旧マップの独自キーはH3変換に渡さない。
                if (preg_match('/^[0-9a-f]{15}$/D', $origin) && preg_match('/^[0-9a-f]{15}$/D', $hex)) {
                    $external[] = $hex;
                }
                continue;
            }
            $x = $from[1] - $to[1];
            $y = $from[2] - $to[2];
            $result[$hex] = max(abs($x), abs($y), abs($x - $y));
        }
        if ($external) {
            // 基底セルの境界や五角形は座標系が回転する。候補をまとめ、既存のH3ライブラリで処理する。
            $output = Process::path(base_path())->timeout(5)->input(json_encode($external, JSON_THROW_ON_ERROR))
                ->run(['node', 'resources/js/support/fairy-distances.mjs', $origin])->throw()->output();
            $result += json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        }
        return $result;
    }

    /** 解像度8の同一基底内では、H3の各桁を交互に回転・拡大して共通の六角格子に展開できる。 */
    private static function coordinates(string $hex): ?array
    {
        if (!preg_match('/^88[0-9a-f]{13}$/D', $hex)) {
            return null;
        }
        $id = (int) hexdec($hex);
        $base = ($id >> 45) & 127;
        if (in_array($base, [4,14,24,38,49,58,63,72,83,97,107,117], true)) {
            return null;
        }
        $x = $y = 0;
        for ($r = 1; $r <= 8; $r++) {
            $digit = ($id >> (45 - 3 * $r)) & 7;
            [$x, $y] = $r % 2 ? [2*$x + $y, 3*$y - $x] : [3*$x - $y, $x + 2*$y];
            $x += ($digit >> 2) - ($digit & 1);
            $y += (($digit >> 1) & 1) - ($digit & 1);
        }
        return [$base, $x, $y];
    }
}

<?php

namespace App\Services;

final class LevelCalculator
{
    /** @param array<int,int> $thresholds レベル順の累計EXP表 */
    public static function fromExp(int $exp, array $thresholds): int
    {
        $level = 1;
        foreach ($thresholds as $candidate => $required) {
            if ($exp < $required) {
                break;
            }
            $level = $candidate;
        }

        return $level;
    }

    public static function percent(int $exp, array $thresholds): float
    {
        $level = self::fromExp($exp, $thresholds);
        $next = $thresholds[$level + 1] ?? null;
        if ($next === null) {
            return 100.0;
        }

        $start = $thresholds[$level];

        // 先に整数で百分率の小数第2位まで求め、レベルアップ直前の100%への丸めを防ぐ。
        return intdiv((max($start, $exp) - $start) * 10000, $next - $start) / 100;
    }
}

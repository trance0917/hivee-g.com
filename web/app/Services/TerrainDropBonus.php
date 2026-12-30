<?php

namespace App\Services;

/** 所属村の周辺地形による補正。抽選は整数の口数、表示だけを百分率にする。 */
final class TerrainDropBonus
{
    /** 通常収穫は等級名、ボスはノーマル全品の添字。元の設定値を変更しない。 */
    public static function apply(array $weights, int $percent, string|int|array $normal = 'normal'): array
    {
        if ($percent <= 0) {
            return $weights;
        }
        if (is_array($normal)) {
            // ボスの0.1%単位の口数だけを按分する。通常収穫の大きな重みには分母を掛けない。
            $normals = array_intersect_key($weights, array_flip($normal));
            $base = array_sum($normals);
            $higher = array_sum($weights) - $base;
            if (! $base || ! $higher) {
                return $weights;
            }
            $adjusted = self::apply(['normal' => $base, 'higher' => $higher], $percent);
            // 等級群ごとの比率を維持するため、分母をそろえ、丸めずに整数で配分する。
            foreach ($weights as $index => $weight) {
                $weights[$index] = $weight * (isset($normals[$index])
                    ? $adjusted['normal'] * $higher
                    : $adjusted['higher'] * $base);
            }

            return $weights;
        }
        $increase = (array_sum($weights) - $weights[$normal]) * $percent;
        if ($increase > $weights[$normal] * 100) {
            // 管理者がレア以上を高確率に設定した場合は、比率を保ったまま合計100%を上限にする。
            $weights[$normal] = 0;

            return $weights;
        }
        foreach ($weights as $grade => $weight) {
            $weights[$grade] = $grade === $normal ? $weight * 100 - $increase : $weight * (100 + $percent);
        }

        return $weights;
    }

    public static function percentages(array $weights): array
    {
        // ボスの最小設定0.1%を5%増やした0.105%も表示できる精度を保つ。
        $total = array_sum($weights);

        return array_map(static fn (int $weight) => round(100 * $weight / $total, 3), $weights);
    }
}

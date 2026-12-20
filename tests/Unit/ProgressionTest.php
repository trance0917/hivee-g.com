<?php

namespace Tests\Unit;

use Tests\TestCase;

final class ProgressionTest extends TestCase
{
    public function test_spirit_tree_step_doubles_after_each_tenth_level(): void
    {
        // Lv10までは+100、Lv11から+200。終盤も増加幅に上限を設けない。
        $this->assertCurve(config('progression.spirit_tree'), 500, 10, [
            100, 200, 400, 800, 1600, 3200, 6400, 12_800, 25_600, 51_200,
        ]);
    }

    public function test_fairy_step_increases_by_fifty_after_each_fifth_level(): void
    {
        // Lv6から+150、Lv11から+200と、増加幅そのものに50ずつ加える。
        $this->assertCurve(config('progression.character'), 150, 5, [
            100, 150, 200, 250, 300, 350, 400, 450, 500, 550,
        ]);
    }

    private function assertCurve(array $curve, int $first, int $interval, array $steps): void
    {
        // 設定の累計値から1レベル分の必要量を取り出し、増加幅の切替が1レベルずれても検出する。
        $cap = count($steps) * $interval;
        $this->assertSame(range(1, $cap), array_keys($curve));
        $this->assertSame(0, $curve[1]);
        $this->assertSame($first, $curve[2]);
        $previous = $first;
        for ($level = 3; $level <= $cap; $level++) {
            $required = $curve[$level] - $curve[$level - 1];
            $this->assertSame($steps[intdiv($level - 1, $interval)], $required - $previous, "Lv{$level}");
            $previous = $required;
        }
    }
}

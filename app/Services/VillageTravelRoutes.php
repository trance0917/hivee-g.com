<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use SplPriorityQueue;

class VillageTravelRoutes
{
    // 参照元のRouteControllerと同じく、地形係数1.00につき10秒。
    private const SECONDS_PER_COST = 10;

    /**
     * 同じ目的地に向かう複数の出発村を一度のグラフ読込で比較する。
     * マス数・所要時間・描画用のセル列は、すべて同じ最小コスト経路から返す。
     *
     * @param array<int, int> $origins
     * @return array<int, array{steps: int, seconds: int, path: list<string>}>
     */
    public function toDestination(int $destination, array $origins): array
    {
        if ($origins === []) {
            return [];
        }
        $villages = DB::table('villages as v')->join('terrains as t', 't.code', '=', 'v.terrain_code')
            ->whereRaw('COALESCE(v.can_pass, t.can_pass) = 1')
            ->where('t.movement_cost', '>=', 0)
            ->get(['v.id', 'v.hex_id', 't.movement_cost']);
        $ids = [];
        $costs = [];
        foreach ($villages as $village) {
            $ids[$village->hex_id] = $village->id;
            // decimal(4,2)を整数にして経路比較・秒の切り上げで浮動小数誤差を出さない。
            $costs[$village->id] = (int) round($village->movement_cost * 100);
        }
        if (!isset($costs[$destination])) {
            return [];
        }

        $incoming = [];
        foreach (DB::table('village_neighbors')->cursor() as $edge) {
            if (isset($ids[$edge->hex_id], $ids[$edge->neighbor_hex_id])) {
                $incoming[$ids[$edge->neighbor_hex_id]][] = $ids[$edge->hex_id];
            }
        }

        // 逆向きDijkstra。実際の進行方向では previous → current なので current の地形係数を加える。
        // 同じコストなら通るマスが少ない方を採用し、見積もりと出発時の距離を揃える。
        $best = [$destination => [0, 0]];
        $nextHop = [];
        $frontier = new SplPriorityQueue;
        $frontier->setExtractFlags(SplPriorityQueue::EXTR_BOTH);
        $frontier->insert($destination, [0, 0]);
        while (!$frontier->isEmpty()) {
            ['data' => $current, 'priority' => $priority] = $frontier->extract();
            [$cost, $steps] = $best[$current];
            if ($priority !== [-$cost, -$steps]) {
                continue;
            }
            $candidate = [$cost + $costs[$current], $steps + 1];
            foreach ($incoming[$current] ?? [] as $previous) {
                if (!isset($best[$previous]) || $candidate < $best[$previous]) {
                    $best[$previous] = $candidate;
                    $nextHop[$previous] = $current;
                    $frontier->insert($previous, [-$candidate[0], -$candidate[1]]);
                }
            }
        }

        $routes = [];
        $hexes = array_flip($ids);
        foreach ($origins as $origin) {
            if (isset($best[$origin])) {
                // 先頭は出発マス。移動距離には次のマスから目的地までを数える。
                $path = [(string) $hexes[$origin]];
                for ($v = $origin; $v !== $destination; $v = $nextHop[$v]) {
                    $path[] = (string) $hexes[$nextHop[$v]];
                }
                $routes[$origin] = [
                    'steps' => count($path) - 1,
                    'seconds' => intdiv($best[$origin][0] * self::SECONDS_PER_COST + 99, 100),
                    'path' => $path,
                ];
            }
        }
        return $routes;
    }
}

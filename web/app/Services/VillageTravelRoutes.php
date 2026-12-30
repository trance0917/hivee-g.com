<?php

namespace App\Services;

use App\Models\Terrain;
use Illuminate\Support\Facades\DB;
use SplPriorityQueue;

class VillageTravelRoutes
{
    // 参照元のRouteControllerと同じく、地形係数1.00につき10秒。
    private const SECONDS_PER_COST = 10;

    // 熟練度と同じ0.01ポイント単位。マス単位で秒に丸めずに経路を比較する。
    private const COST_SCALE = 10_000;

    /** 妖精を先に選ぶ場合は経路列を作らず、到達可能な候補だけを一括で返す。 */
    public function destinations(string $origin, bool $harvest, bool $allowLocal, ?int $range = null, ?string $home = null): array
    {
        $cells = DB::table('villages as v')->join('terrains as t', 't.code', '=', 'v.terrain_code')
            ->where('t.movement_cost', '>=', 0)
            // 駐屯先は Village::allowsStationing と同じマス単位で判定。経路・収穫には適用しない。
            ->selectRaw('v.hex_id, v.terrain_code, COALESCE(v.can_pass,t.can_pass) as passable,
                CASE WHEN v.disbands_at IS NULL OR v.disbands_at > ?
                    THEN COALESCE(v.is_developable,t.is_developable) ELSE 0 END as station', [now()])
            ->get()->keyBy('hex_id');
        if (!isset($cells[$origin])) {
            return [];
        }
        $available = $harvest ? DB::table('terrain_harvest_items')->groupBy('terrain_code')
            ->havingRaw('COUNT(*) = 7')->pluck('terrain_code')->flip() : collect();
        $out = $back = [];
        foreach (DB::table('village_neighbors')->select('hex_id', 'neighbor_hex_id')->cursor() as $edge) {
            $out[$edge->hex_id][] = $edge->neighbor_hex_id;
            if ($harvest) {
                $back[$edge->neighbor_hex_id][] = $edge->hex_id;
            }
        }
        // 通行不可のマスにも到達印だけを付け、そこから先へは進まない。
        $reachable = static function (array $edges) use ($origin, $cells): array {
            $seen = [$origin => true];
            $queue = $cells[$origin]->passable ? [$origin] : [];
            while ($queue !== []) {
                foreach ($edges[array_pop($queue)] ?? [] as $next) {
                    if (isset($seen[$next]) || !isset($cells[$next])) {
                        continue;
                    }
                    $seen[$next] = true;
                    if ($cells[$next]->passable) {
                        $queue[] = $next;
                    }
                }
            }
            return $seen;
        };
        $targets = $reachable($out);
        if ($harvest) {
            $targets = array_intersect_key($targets, $reachable($back));
        }
        $result = [];
        foreach ($targets as $hex => $_) {
            $hex = (string) $hex;
            $cell = $cells[$hex];
            if ($harvest ? ($hex !== $origin || $allowLocal) && $available->has($cell->terrain_code)
                // 固定地形も通過・収穫はできる。古いマス設定が残っていても駐屯先からだけは除外する。
                : $hex !== $origin && $cell->passable && $cell->station && ! Terrain::prohibitsSettlement($cell->terrain_code)) {
                $result[] = $hex;
            }
        }
        if ($range === null) {
            return $result;
        }
        // 遠くの駐屯地からでも、所属村への帰還だけは可能にする。
        $distance = $this->directDistances($origin, $result, $out);
        $eligible = array_filter($result, static fn ($hex) =>
            (!$harvest && $hex === $home) || ($distance[$hex] ?? PHP_INT_MAX) <= $range);
        // 駐屯を繰り返しても所属村の半径を越えない。狩場は駐屯地だけを起点にする。
        if (!$harvest && $home !== null && $home !== $origin) {
            $fromHome = $this->directDistances($home, array_values($eligible), $out);
            $eligible = array_filter($eligible, static fn ($hex) => ($fromHome[$hex] ?? PHP_INT_MAX) <= $range);
        }
        return array_values($eligible);
    }

    /** 所属村からの距離判定は通行可能な経路を要求しない。 */
    public function directDistances(string $origin, array $targets, ?array $out = null): array
    {
        $distance = FairyRange::distances($origin, $targets);
        // H3以前の独自キーでは、通行不可を含む隣接関係で最小マス数を求める。
        if (count($distance) < count($targets)) {
            if ($out === null) {
                $out = [];
                foreach (DB::table('village_neighbors')->select('hex_id', 'neighbor_hex_id')->cursor() as $edge) {
                    $out[$edge->hex_id][] = $edge->neighbor_hex_id;
                }
            }
            $queue = [$origin];
            $depth = [$origin => 0];
            for ($i = 0; isset($queue[$i]); $i++) {
                $at = $queue[$i];
                foreach ($out[$at] ?? [] as $next) {
                    if (!isset($depth[$next])) {
                        $depth[$next] = $depth[$at] + 1;
                        $queue[] = $next;
                    }
                }
            }
            $distance += $depth;
        }
        return $distance;
    }

    /**
     * 同じ目的地に向かう複数の出発村を一度のグラフ読込で比較する。
     * マス数・所要時間・描画用のセル列は、すべて同じ最小コスト経路から返す。
     *
     * @param array<int, int> $origins
     * @return array<int, array{steps: int, seconds: int, path: list<string>, distance?: int, segments?: list<array{int,int}>, retrace?: list<array{int,int}>}>
     */
    public function toDestination(int $destination, array $origins, ?int $harvestEndpoint = null, bool $returnFromDestination = false, ?TravelBonuses $bonuses = null, bool $withRetrace = false, bool $withDistance = true): array
    {
        if ($origins === []) {
            return [];
        }
        $villages = DB::table('villages as v')->join('terrains as t', 't.code', '=', 'v.terrain_code')
            ->where(fn ($q) => $q->whereRaw('COALESCE(v.can_pass, t.can_pass) = 1')
                ->when($harvestEndpoint !== null, fn ($q) => $q->orWhere('v.id', $harvestEndpoint)))
            ->where('t.movement_cost', '>=', 0)
            ->get(['v.id', 'v.hex_id', 'v.terrain_code', 't.movement_cost']);
        $ids = [];
        $costs = [];
        $discounts = [];
        foreach ($villages as $village) {
            $ids[$village->hex_id] = $village->id;
            // decimal(4,2)を整数にして経路比較・秒の切り上げで浮動小数誤差を出さない。
            $base = (int) round($village->movement_cost * 100);
            $reduction = $bonuses?->at($village->id, $village->terrain_code) ?? 0;
            if ($reduction && $base) {
                $discounts[$village->id] = $reduction;
            }
            $costs[$village->id] = $base * (self::COST_SCALE - $reduction);
        }
        if (!isset($costs[$destination])) {
            return [];
        }

        $incoming = [];
        foreach (DB::table('village_neighbors')->cursor() as $edge) {
            if (isset($ids[$edge->hex_id], $ids[$edge->neighbor_hex_id])) {
                $from = $ids[$edge->hex_id];
                $to = $ids[$edge->neighbor_hex_id];
                if ($returnFromDestination) {
                    $incoming[$from][] = $to;
                } else {
                    $incoming[$to][] = $from;
                }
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
            foreach ($incoming[$current] ?? [] as $previous) {
                // 復路は収穫地から順方向に探索し、各駐屯地までの最短路を一度で求める。
                $candidate = [$cost + $costs[$returnFromDestination ? $previous : $current], $steps + 1];
                if (!isset($best[$previous]) || $candidate < $best[$previous]) {
                    $best[$previous] = $candidate;
                    $nextHop[$previous] = $current;
                    $frontier->insert($previous, [-$candidate[0], -$candidate[1]]);
                }
            }
        }

        $routes = [];
        $hexes = array_flip($ids);
        // 距離は片道だけ計算し、復路には出発時の範囲を再適用しない。
        // 基底セルをまたぐ長距離でも、範囲判定をしない討伐なら外部のH3計算は不要。
        $distance = $returnFromDestination || ! $withDistance ? [] : FairyRange::distances((string) $hexes[$destination],
            array_map('strval', array_intersect_key($hexes, array_flip($origins))));
        foreach ($origins as $origin) {
            if (isset($best[$origin])) {
                // 先頭は出発マス。移動距離には次のマスから目的地までを数える。
                $cells = [$origin];
                for ($v = $origin; $v !== $destination; $v = $nextHop[$v]) {
                    $cells[] = $nextHop[$v];
                }
                // 復路も実際に入る順に区間を積算。往路の出発地は復路では最後の進入先になる。
                if ($returnFromDestination) {
                    $cells = array_reverse($cells);
                }
                $total = $best[$origin][0];
                $seconds = $total * self::SECONDS_PER_COST / (100 * self::COST_SCALE);
                $route = ['steps' => count($cells) - 1, 'seconds' => (int) ceil($seconds),
                    'path' => array_map(static fn ($id) => (string) $hexes[$id], $cells)];
                if (! $returnFromDestination && $withDistance) {
                    $route['distance'] = $distance[$hexes[$origin]] ?? $route['steps'];
                }
                $timed = $discounts && array_intersect_key(array_flip(array_slice($cells, 1)), $discounts);
                $retrace = $withRetrace && $route['steps'] > 1 && ($timed || isset($discounts[$origin]));
                if ($timed || $retrace) {
                    // 復路の編成が後から変わっても、各区間を元の時間の20%未満にしないための記録。
                    foreach ($cells as $index => $id) {
                        $remaining = self::COST_SCALE - ($discounts[$id] ?? 0);
                        $segment = [intdiv($costs[$id], $remaining), $remaining];
                        if ($timed && $index > 0) {
                            $route['segments'][] = $segment;
                        }
                        // 討伐の途中撤退は通常の復路と道が異なる場合がある。往路順で戻り先の時間も控える。
                        if ($retrace && $index < $route['steps']) {
                            $route['retrace'][] = $segment;
                        }
                    }
                }
                $routes[$origin] = $route;
            }
        }
        return $routes;
    }
}

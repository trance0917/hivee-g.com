<?php

namespace App\Services\Bosses;

use App\Models\Village;
use App\Services\ExpeditionBooking;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class BossTravel
{
    public function __construct(private ExpeditionBooking $booking) {}

    public function active(int $owner): array
    {
        // 討伐履歴や他の参加者を読み込まず、自分の未帰着の妖精を一括取得する。
        return DB::table('characters as c')
            ->join('boss_sorties as s', 's.id', '=', 'c.boss_sortie_id')
            ->join('boss_events as e', 'e.id', '=', 's.event_id')
            ->join('villages as v', 'v.id', '=', 'e.village_id')
            ->where('c.user_id', $owner)->where('s.user_id', $owner)->whereColumn('c.id', 's.character_id')
            ->orderBy('s.id')
            ->get(['s.character_id', 's.event_id', 's.stats', 's.sent_at', 's.arrives_at', 's.returns_at',
                'e.next_at', 'e.rules->name as name', 'e.village_id', 'v.hex_id as target'])
            ->map(function ($row) {
                $stats = json_decode($row->stats, true, flags: JSON_THROW_ON_ERROR);
                $route = $stats['route'] ?? $this->legacyRoute($row->event_id, $stats['origin'], $row->village_id);
                $turn = null;
                if ($row->returns_at !== null) {
                    $turn = $stats['return_started_at'] ?? $this->legacyTurn($row, $stats['back']);
                }

                return [
                    'character_id' => $row->character_id, 'event_id' => $row->event_id, 'name' => $row->name,
                    'target' => $row->target, 'route' => $route, 'sent_at' => $row->sent_at, 'arrives_at' => $row->arrives_at,
                    'next_at' => $row->next_at, 'return_started_at' => $turn, 'returns_at' => $row->returns_at,
                ];
            })->all();
    }

    // 改修前の派遣だけは現在の道で補完する。定期同期のたびに経路を探索しない。
    private function legacyRoute(int $event, int $origin, int $destination): array
    {
        return Cache::remember("boss-travel:{$event}:{$origin}:{$destination}", 86400, function () use ($origin, $destination) {
            // 旧派遣の再現にも距離制限はなく、往復経路だけを使う。
            $leg = $this->booking->journeys(Village::findOrFail($destination), [$origin], withDistance: false)[$origin] ?? null;

            return ['out' => $leg['out']['path'] ?? [], 'back' => $leg['back']['path'] ?? []];
        });
    }

    private function legacyTurn(object $row, int $back): int
    {
        // 旧データで往路の途中に帰還した場合、比例配分で切り上げた復路秒数から往路秒数を復元する。
        $out = $row->arrives_at - $row->sent_at;
        $total = $row->returns_at - $row->sent_at;

        return $total >= $out + $back
            ? $row->returns_at - $back
            : $row->sent_at + intdiv($total * $out, $out + $back);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// 同じ出現・妖精の再派遣は別の行。ステータスは派遣時点で固定する。
final class BossSortie extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['stats' => 'array', 'last_round' => 'array', 'lost' => 'boolean'];

    public function retreat(int $at, string $reason): void
    {
        $this->reason = $reason;
        // 到着前の引き返しも、再読込後に実際の折り返し地点を再現する。
        $stats = ['return_started_at' => $at] + $this->stats;
        $progress = min(1, max(0, $at - $this->sent_at) / max(1, $this->arrives_at - $this->sent_at));
        $seconds = $progress * $stats['back'];
        if ($progress < 1 && isset($stats['retrace'])) {
            // 通過済みの区間と歩きかけの端数だけを、逆向きの進入時間に換算する。
            $seconds = 0;
            $offsets = $stats['retrace']['offsets'] ?? [];
            $out = $stats['route']['out_offsets'] ?? null;
            $previous = 0;
            foreach ($offsets as $i => $offset) {
                $end = $out[$i] ?? ($i + 1) / count($offsets);
                if ($end > $progress) {
                    $fraction = ($progress - $previous) / ($end - $previous);
                    $start = $offsets[$i - 1] ?? 0;
                    $turn = $start + ($offset - $start) * $fraction;
                    $stats['route']['turn_from'] = $turn;
                    $stats['route']['turn_offsets'] = $offsets;
                    $seconds = $turn * $stats['retrace']['seconds'];
                    break;
                }
                $previous = $end;
            }
        }
        $this->stats = $stats;
        $this->returns_at = $at + (int) ceil(round($seconds, 9));
    }
}

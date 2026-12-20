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
        $this->stats = ['return_started_at' => $at] + $this->stats;
        $this->returns_at = $at + min($this->stats['back'], (int) ceil(max(0, $at - $this->sent_at) * $this->stats['back'] / max(1, $this->arrives_at - $this->sent_at)));
    }
}

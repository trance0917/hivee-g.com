<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $codes = ['twin_harvest_bell', 'golden_harvest_bells', 'midnight_harvest_bells'];
        $ids = DB::table('items')->whereIn('code', $codes)->pluck('id', 'code');
        if ($ids->count() !== 3) {
            throw new RuntimeException('ログインボーナスに必要な収穫の鈴3種を先に登録してください。');
        }
        $rows = [];
        for ($day = 0; $day <= 30; $day++) {
            $rewards = match (true) {
                $day === 30 => $codes,
                $day === 15 => [$codes[2]],
                in_array($day, [5, 10, 26, 27, 28, 29], true) => [$codes[1]],
                default => [$codes[0]],
            };
            foreach ($rewards as $code) {
                $rows[] = ['streak_day' => $day, 'item_id' => $ids[$code], 'quantity' => 1];
            }
        }
        DB::table('login_bonus_rewards')->insert($rows);
    }

    public function down(): void
    {
        DB::table('login_bonus_rewards')->whereBetween('streak_day', [0, 30])->delete();
    }
};

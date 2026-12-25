<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // ボス導入時の既存品目に初回だけ単価を設定する。管理画面で設定済みの価格は維持する。
        $prices = [
            10 => ['boss_heal_30'],
            15 => ['boss_heal_50'],
            30 => ['boss_fruit_10', 'boss_wing_1', 'boss_dew_10', 'boss_guard_20', 'boss_heal_100'],
            50 => ['boss_fruit_30', 'boss_wing_2', 'boss_dew_30', 'boss_guard_40', 'boss_heal_200'],
            80 => ['boss_fruit_50', 'boss_wing_3', 'boss_dew_50', 'boss_guard_60'],
        ];
        DB::transaction(function () use ($prices) {
            foreach ($prices as $price => $codes) {
                DB::table('items')->whereIn('code', $codes)->whereNull('shop_price_coins')
                    ->update(['shop_price_coins' => $price]);
            }
        });
    }

    public function down(): void
    {
        // 旧版は販売候補に討伐用品を含まない。既存の設定額と移行後の改定額を消さずに残す。
    }
};

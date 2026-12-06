<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const GRADES = [
        'rare' => ['moonlight_nectar', 'golden_harvest_bells'],
        'super_rare' => ['starcrown_nectar', 'midnight_harvest_bells'],
    ];

    public function up(): void
    {
        DB::transaction(function () {
            foreach (self::GRADES as $rarity => $codes) {
                DB::table('items')->whereIn('code', $codes)->update(['rarity' => $rarity]);
            }
        });
    }

    public function down(): void
    {
        DB::table('items')->whereIn('code', array_merge(...array_values(self::GRADES)))
            ->update(['rarity' => 'normal']);
    }
};

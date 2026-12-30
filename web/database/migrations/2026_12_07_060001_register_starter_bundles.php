<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PACKS = [
        'starter_pack' => ['初心者パック', 300, [3, 1, 1, 3, 1, 1, 1]],
        'starter_pack_plus' => ['初心者パック＋', 400, [3, 2, 1, 3, 2, 1, 2]],
        'starter_pack_plus_plus' => ['初心者パック＋＋', 700, [5, 3, 2, 5, 3, 2, 5]],
    ];

    public function up(): void
    {
        $contents = ['twin_harvest_bell', 'golden_harvest_bells', 'midnight_harvest_bells',
            'leafdew_nectar', 'moonlight_nectar', 'starcrown_nectar', 'warehouse_expansion_ticket'];
        DB::transaction(function () use ($contents) {
            $ids = DB::table('items')->whereIn('code', $contents)->pluck('id', 'code');
            foreach (self::PACKS as $code => [$name, $price, $quantities]) {
                $id = DB::table('shop_bundles')->insertGetId(['code' => $code, 'name' => $name, 'price' => $price,
                    'purchase_limit' => 1, 'is_active' => true, 'note' => '単品購入より{savings}コインお得']);
                foreach ($contents as $i => $item) {
                    DB::table('shop_bundle_items')->insert(['bundle_id' => $id, 'item_id' => $ids[$item],
                        'quantity' => $quantities[$i], 'position' => $i]);
                }
            }
        });
    }

    public function down(): void
    {
        DB::table('shop_bundles')->whereIn('code', array_keys(self::PACKS))->delete();
    }
};

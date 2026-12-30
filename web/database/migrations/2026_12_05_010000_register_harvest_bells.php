<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // 画像の固定コード、表示名、通常収穫の追加抽選数。銀鈴は既存の画像URLを引き継ぐ。
    private const BELLS = [
        'twin_harvest_bell' => ['双穂の稲鈴', 1],
        'golden_harvest_bells' => ['豊穣の双鈴', 2],
        'midnight_harvest_bells' => ['宵実りの三鈴', 3],
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            $category = DB::table('item_categories')->where('code', 'consumable')->sole();
            foreach (self::BELLS as $code => [$name, $bonus]) {
                DB::table('items')->updateOrInsert(['code' => $code], [
                    'category_id' => $category->id, 'name' => $name, 'unit_weight' => 10,
                    'description' => "収穫時に鳴らすと、妖精が通常の収穫品をさらに{$bonus}個見つける。一度使うと消費する。",
                ]);
                $itemId = DB::table('items')->where('code', $code)->value('id');
                DB::table('consumable_effects')->updateOrInsert(
                    ['item_id' => $itemId, 'effect_code' => 'additional_harvest_draws'], ['value' => $bonus]
                );
            }
        });
    }

    public function down(): void
    {
        // すでに配布・配置された鈴とその在庫を保持し、この機能で付けた効果だけ外す。
        DB::table('consumable_effects')->where('effect_code', 'additional_harvest_draws')
            ->whereIn('item_id', DB::table('items')->select('id')->whereIn('code', array_keys(self::BELLS)))->delete();
    }
};

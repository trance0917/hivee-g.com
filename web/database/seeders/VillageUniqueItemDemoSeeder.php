<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** 梅田付近の2村で、専用画像と未制作時の表示を見比べるための手動シーダー。 */
class VillageUniqueItemDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('村独自アイテムのテスト配置はローカルまたはテスト環境で実行してください。');
        }

        $villages = [
            '882e6105e1fffff' => [
                'rates' => [2500, 0],
                'items' => [['normal', 'umeda_reed_whistle', '葦の小笛', '乾いた葦を削って作った、澄んだ音の小さな笛。', 12]],
            ],
            '882e61053bfffff' => [
                'rates' => [2500, 1000],
                'items' => [
                    ['normal', 'umeda_copper_ticket', '梅紋の銅札', '表に梅の紋を打ち出した、小さな銅の記念札。', 18],
                    ['rare', 'umeda_plum_amber', '梅花の琥珀飾り', '一輪の梅を琥珀に閉じ込め、紅の房を添えた飾り。', 6],
                ],
            ],
        ];

        DB::transaction(function () use ($villages) {
            $category = DB::table('item_categories')->where('code', 'other')->value('id');
            if (! $category) {
                throw new RuntimeException('品目分類 other が必要です。');
            }

            foreach ($villages as $hex => ['rates' => [$normal, $rare], 'items' => $items]) {
                $id = DB::table('villages')->where('hex_id', $hex)->lockForUpdate()->value('id');
                if (! $id) {
                    throw new RuntimeException("テスト対象の村がありません: {$hex}");
                }
                if (DB::table('village_special_drop_tables')->where('village_id', $id)->exists()) {
                    // 再実行時は残数や調整済みの確率を維持する。他の用途の設定には追記しない。
                    foreach ($items as [$rarity, $code]) {
                        $placed = DB::table('village_special_drop_items as stock')->join('items', 'items.id', '=', 'stock.item_id')
                            ->where('stock.village_id', $id)->where('stock.rarity', $rarity)->where('items.code', $code)->exists();
                        if (! $placed) {
                            throw new RuntimeException("既存の配置と重なるため変更を中止しました: {$hex}");
                        }
                    }
                    continue;
                }
                DB::table('village_special_drop_tables')->insert(['village_id' => $id, 'normal_rate_bps' => $normal, 'rare_rate_bps' => $rare]);
                foreach ($items as [$rarity, $code, $name, $description, $quantity]) {
                    $item = DB::table('items')->where('code', $code)->first();
                    if ($item && ($item->name !== $name || (int) $item->category_id !== (int) $category)) {
                        throw new RuntimeException("既存の品目コードと重複しています: {$code}");
                    }
                    $itemId = $item?->id ?? DB::table('items')->insertGetId([
                        'code' => $code, 'name' => $name, 'description' => $description, 'category_id' => $category, 'unit_weight' => 10,
                    ]);
                    DB::table('village_special_drop_items')->insert([
                        'village_id' => $id, 'item_id' => $itemId, 'rarity' => $rarity,
                        'initial_quantity' => $quantity, 'remaining_quantity' => $quantity, 'weight' => 1,
                    ]);
                }
            }
        });
    }
}

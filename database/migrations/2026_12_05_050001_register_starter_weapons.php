<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // code、品名、武器種、系統、得意効果、材料。販売価格は他の商品と同じconfig/shop.phpに置く。
    private const WEAPONS = [
        ['twig_bow', '若枝の弓', 'bow', '弓', 1, 'hunting_normal_quantity', ['reed' => 3, 'hare_fur' => 1]],
        ['amber_sword', '琥珀の剣', 'sword', '剣', 1, 'hunting_rare_quantity', ['iron_ore' => 3, 'arca' => 1]],
        ['bud_staff', '芽吹きの杖', 'staff', '杖', 2, 'gathering_rare_quantity', ['reed' => 3, 'mugwort' => 2]],
        ['leaf_sickle', '若葉の鎌', 'sickle', '鎌', 2, 'gathering_normal_quantity', ['iron_ore' => 2, 'reed' => 2]],
    ];

    public function up(): void
    {
        DB::transaction(function () {
            $category = DB::table('item_categories')->where('code', 'equipment')->sole()->id;
            foreach (self::WEAPONS as [$code, $name, $type, $label, $specialty, $stat, $ingredients]) {
                DB::table('weapon_types')->insert(['code' => $type, 'name' => $label, 'bonus_specialty' => $specialty]);
                DB::table('weapon_type_effects')->insert(['weapon_type_code' => $type, 'stat_code' => $stat, 'operation' => 'add', 'value' => 1]);
                $id = DB::table('items')->insertGetId(['code' => $code, 'name' => $name, 'category_id' => $category, 'unit_weight' => 10]);
                DB::table('equipment_definitions')->insert(['item_id' => $id, 'slot_code' => 'weapon', 'weapon_type_code' => $type]);
                DB::table('equipment_effects')->insert(['item_id' => $id, 'stat_code' => 'bag_capacity', 'operation' => 'add', 'value' => 10]);

                $recipe = DB::table('craft_recipes')->insertGetId(['code' => $code, 'output_item_id' => $id, 'output_quantity' => 1]);
                foreach ($ingredients as $material => $quantity) {
                    $item = DB::table('items')->where('code', $material)->sole();
                    DB::table('craft_recipe_ingredients')->insert(['recipe_id' => $recipe, 'item_id' => $item->id, 'quantity' => $quantity]);
                }
            }
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            // 既に所有・装備・配置された武器や製作履歴は外部キーで保護し、全体を巻き戻す。
            foreach (self::WEAPONS as [$code, , $type]) {
                $id = DB::table('items')->where('code', $code)->sole()->id;
                DB::table('craft_recipes')->where('code', $code)->delete();
                DB::table('equipment_definitions')->where('item_id', $id)->delete();
                DB::table('items')->where('id', $id)->delete();
                DB::table('weapon_types')->where('code', $type)->delete();
            }
        });
    }
};

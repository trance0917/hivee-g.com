<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // 初期値だけを登録し、運用中の必要個数は既存の製作レシピを参照する。
    public function up(): void
    {
        DB::transaction(function () {
            $crystal = DB::table('items')->insertGetId([
                'code' => 'spirit_crystal', 'name' => '霊晶', 'rarity' => 'epic',
                'category_id' => DB::table('item_categories')->where('code', 'other')->sole()->id,
                'description' => '討伐で得たエピック素材から精製する結晶。武器の製作に使える。',
            ]);
            $items = DB::table('items')->pluck('id', 'code');
            $add = function ($code, $from, $amount, $to) {
                $recipe = DB::table('craft_recipes')->insertGetId(['code' => 'spirit_'.$code, 'output_item_id' => $to, 'output_quantity' => 1]);
                DB::table('craft_recipe_ingredients')->insert(['recipe_id' => $recipe, 'item_id' => $from, 'quantity' => $amount]);
            };
            foreach (['tomori', 'shio', 'gonta', 'yuki'] as $boss) {
                foreach ([3, 7] as $grade) {
                    $code = "boss_{$boss}_{$grade}";
                    $add($code, $items[$code], 1, $crystal);
                }
            }
            foreach (['twig_bow', 'amber_sword', 'bud_staff', 'leaf_sickle'] as $code) {
                $add($code, $crystal, 3, $items[$code]);
            }
        });
    }

    public function down(): void
    {
        // 製作履歴・既得品を壊さない。利用開始後は差分で価格やレシピを変更する。
        DB::transaction(function () {
            $recipes = DB::table('craft_recipes')->whereIn('code', [
                'spirit_boss_tomori_3', 'spirit_boss_tomori_7', 'spirit_boss_shio_3', 'spirit_boss_shio_7',
                'spirit_boss_gonta_3', 'spirit_boss_gonta_7', 'spirit_boss_yuki_3', 'spirit_boss_yuki_7',
                'spirit_twig_bow', 'spirit_amber_sword', 'spirit_bud_staff', 'spirit_leaf_sickle',
            ])->pluck('id');
            DB::table('craft_recipe_ingredients')->whereIn('recipe_id', $recipes)->delete();
            DB::table('craft_recipes')->whereIn('id', $recipes)->delete();
            DB::table('items')->where('code', 'spirit_crystal')->delete();
        });
    }
};

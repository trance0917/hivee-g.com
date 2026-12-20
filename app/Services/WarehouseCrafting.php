<?php

namespace App\Services;

use App\Models\EquipmentInstance;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class WarehouseCrafting
{
    public function recipes(int $userId, bool $spirit = false): Collection
    {
        $recipes = DB::table('craft_recipes as r')->join('items as i', 'i.id', '=', 'r.output_item_id')
            // ガイドでは霊晶の精製と武器への加工をまとめ、従来の装備欄は武器だけに保つ。
            ->when($spirit, fn ($q) => $q->whereRaw('substr(r.code,1,7) = ?', ['spirit_']),
                fn ($q) => $q->join('equipment_definitions as d', 'd.item_id', '=', 'i.id')->where('d.slot_code', 'weapon'))
            ->orderBy('r.id')->get(['r.id', 'i.code', 'i.name', 'r.output_quantity']);
        $materials = DB::table('craft_recipe_ingredients as m')->join('items as i', 'i.id', '=', 'm.item_id')
            ->leftJoin('user_items as stock', fn ($join) => $join->on('stock.item_id', '=', 'm.item_id')->where('stock.user_id', $userId))
            ->whereIn('m.recipe_id', $recipes->pluck('id'))->orderBy('m.item_id')
            ->get(['m.recipe_id', 'm.item_id', 'i.name', 'm.quantity', DB::raw('COALESCE(stock.quantity - stock.reserved_quantity, 0) as owned')])->groupBy('recipe_id');
        $copies = EquipmentInstance::stored($userId)->selectRaw('item_id, COUNT(*) AS total')->groupBy('item_id')->pluck('total', 'item_id');
        foreach ($materials->flatten(1) as $material) {
            $material->owned += (int) $copies->get($material->item_id, 0);
        }
        return $recipes->each(fn ($recipe) => $recipe->ingredients = $materials->get($recipe->id, collect())->values());
    }

    public function craft(int $userId, int $recipeId, string $reference, ?int $expectedCost = null): void
    {
        DB::transaction(function () use ($userId, $recipeId, $reference, $expectedCost) {
            User::query()->lockForUpdate()->findOrFail($userId);
            $receipt = DB::table('craft_receipts')->where(['user_id' => $userId, 'reference' => $reference])->first();
            if ($receipt) {
                abort_unless((int) $receipt->recipe_id === $recipeId, 409, '別の製作に使われた取引番号です。');
                return;
            }
            $recipe = DB::table('craft_recipes')->where('id', $recipeId)->sharedLock()->first();
            abort_unless($recipe, 404, 'レシピが見つかりません。');
            $materials = DB::table('craft_recipe_ingredients')->where('recipe_id', $recipeId)->orderBy('item_id')->sharedLock()->get();
            abort_if($materials->isEmpty() || $materials->min('quantity') < 1 || $recipe->output_quantity < 1, 422, 'このレシピは製作できません。');
            // 表示中に管理画面で必要数が変更されたら、消費前に新しい条件を確認してもらう。
            if (str_starts_with($recipe->code, 'spirit_')) {
                abort_unless($materials->count() === 1 && $expectedCost === (int) $materials->first()->quantity, 409,
                    '必要な素材の数が変わりました。内容をご確認ください。');
            }

            // 全材料を引いてから完成品を入れる。超過中でも倉庫の総数が減る製作は可能。
            $net = (int) $recipe->output_quantity - (int) $materials->sum('quantity');
            if ($net > 0) {
                $count = WarehouseStock::used($userId);
                abort_if($count + $net > WarehouseStock::capacity($userId), 409, '完成品を入れると倉庫の上限を超えます。');
            }
            foreach ($materials as $material) {
                WarehouseStock::change($userId, $material->item_id, -(int) $material->quantity);
            }
            WarehouseStock::change($userId, $recipe->output_item_id, $recipe->output_quantity);
            DB::table('craft_receipts')->insert(['user_id' => $userId, 'reference' => $reference,
                'recipe_id' => $recipeId, 'item_id' => $recipe->output_item_id, 'quantity' => $recipe->output_quantity, 'created_at' => now()]);
        }, 3);
    }
}

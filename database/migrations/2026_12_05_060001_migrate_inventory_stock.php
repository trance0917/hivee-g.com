<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            // 同じ品が複数枠にある場合は最も高いグレードを表示に採用。抽選の設定はそのまま使う。
            foreach (['rare', 'super_rare', 'epic'] as $grade) {
                DB::table('items')->whereIn('id', DB::table('terrain_harvest_items')->select('item_id')->where('rarity', $grade))
                    ->update(['rarity' => $grade]);
            }
            DB::table('items')->whereIn('code', ['twig_bow', 'amber_sword'])->update(['rarity' => 'rare']);

            $gear = DB::table('items')->join('item_categories as c', 'c.id', '=', 'items.category_id')
                ->where('c.code', 'equipment')->select('items.id');
            foreach (['user_items', 'character_items'] as $table) {
                DB::table($table)->whereIn('item_id', $gear)->orderBy('id')->chunkById(100, function ($stacks) use ($table) {
                    foreach ($stacks as $stack) {
                        $carrier = $stack->character_id ?? null;
                        $owner = $stack->user_id ?? DB::table('characters')->where('id', $carrier)->sole()->user_id;
                        $row = ['user_id' => $owner, 'item_id' => $stack->item_id, 'carrier_id' => $carrier];
                        for ($left = $stack->quantity; $left > 0; $left -= 200) {
                            DB::table('equipment_instances')->insert(array_fill(0, min($left, 200), $row));
                        }
                        DB::table($table)->where('id', $stack->id)->delete();
                    }
                });
            }
            DB::table('character_equipment as e')->join('characters as c', 'c.id', '=', 'e.character_id')
                ->select(['e.id', 'e.item_id', 'c.user_id'])->chunkById(200, function ($rows) {
                    DB::table('equipment_instances')->insert($rows->map(fn ($r) => [
                        'equipment_id' => $r->id, 'item_id' => $r->item_id, 'user_id' => $r->user_id,
                    ])->all());
                }, 'e.id', 'id');

            $category = DB::table('item_categories')->where('code', 'consumable')->sole();
            $ticket = DB::table('items')->where('code', 'warehouse_expansion_ticket');
            $id = $ticket->value('id') ?? DB::table('items')->insertGetId([
                'category_id' => $category->id, 'code' => 'warehouse_expansion_ticket', 'name' => '倉庫拡張券',
                'unit_weight' => 1, 'description' => '使うと、倉庫に保管できる個数が永久に10個増える。',
            ]);
            DB::table('consumable_effects')->updateOrInsert(['item_id' => $id, 'effect_code' => 'warehouse_capacity'], ['value' => 10]);
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            // 装着分は既存の部位行に残る。倉庫・荷物の現物だけ元の数量形式へ戻す。
            $stocks = DB::table('equipment_instances')->whereNull('equipment_id')
                ->selectRaw('user_id, carrier_id, item_id, COUNT(*) AS quantity')->groupBy('user_id', 'carrier_id', 'item_id')->get();
            foreach ($stocks as $s) {
                $table = $s->carrier_id === null ? 'user_items' : 'character_items';
                $key = $s->carrier_id === null ? ['user_id' => $s->user_id] : ['character_id' => $s->carrier_id];
                $key['item_id'] = $s->item_id;
                if (!DB::table($table)->where($key)->increment('quantity', $s->quantity)) {
                    DB::table($table)->insert($key + ['quantity' => $s->quantity]);
                }
            }
            DB::table('equipment_instances')->delete();
            DB::table('consumable_effects')->where('effect_code', 'warehouse_capacity')
                ->whereIn('item_id', DB::table('items')->select('id')->where('code', 'warehouse_expansion_ticket'))->delete();
        });
    }
};

<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class HarvestCollection
{
    /** 所有者をロックした帰着処理内で累計を更新し、初収穫の印を付けた明細を返す。 */
    public static function record(int $owner, array $rewards): array
    {
        // 購入や製作だけで図鑑に載った品は、まだ収穫したことがない。
        $harvested = DB::table('user_harvest_collection')->where('user_id', $owner)
            ->whereIn('item_id', array_column($rewards, 'item_id'))->where('harvested_quantity', '>', 0)
            ->lockForUpdate()->pluck('item_id')->flip();
        $totals = [];
        foreach ($rewards as $index => $reward) {
            $id = $reward['item_id'];
            if (!isset($totals[$id]) && !$harvested->has($id)) {
                $rewards[$index]['first_harvest'] = true;
            }
            $totals[$id] = ($totals[$id] ?? 0) + $reward['quantity'];
        }
        foreach ($totals as $item => $quantity) {
            $key = ['user_id' => $owner, 'item_id' => $item];
            if (!DB::table('user_harvest_collection')->where($key)->increment('harvested_quantity', $quantity)) {
                DB::table('user_harvest_collection')->insert($key + ['harvested_quantity' => $quantity]);
            }
        }

        return $rewards;
    }

    /** 図鑑と村詳細は同じ枠・同じ所有者の解禁条件を使う。未発見品の識別子や説明はクライアントに送らない。 */
    public static function terrainSlots(int $owner, ?string $terrain = null): Collection
    {
        return DB::table('terrain_harvest_items as s')->join('terrains as t', 't.code', '=', 's.terrain_code')
            ->join('items as i', 'i.id', '=', 's.item_id')->join('item_categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoin('user_harvest_collection as seen', fn ($join) => $join->on('seen.item_id', '=', 'i.id')
                ->where('seen.user_id', $owner))
            ->when($terrain !== null, fn ($q) => $q->where('s.terrain_code', $terrain))
            ->orderBy('t.sort_order')->orderBy('t.code')
            ->orderByRaw("CASE s.rarity WHEN 'normal' THEN 1 WHEN 'rare' THEN 2 WHEN 'super_rare' THEN 3 ELSE 4 END")
            ->orderBy('s.specialty')->get(['t.code as terrain_code', 't.name as terrain_name', 's.rarity', 's.specialty',
                'i.code', 'i.name', 'i.description', 'i.unit_weight', 'c.code as category_code', 'seen.harvested_quantity as quantity'])
            ->map(function ($row) {
                $slot = ['terrain_code' => $row->terrain_code, 'terrain_name' => $row->terrain_name, 'source' => 'terrain',
                    'specialty' => $row->specialty, 'rarity' => $row->rarity, 'quantity' => (int) $row->quantity];
                return $slot['quantity'] > 0 ? $slot + ['code' => $row->code, 'name' => $row->name, 'description' => $row->description,
                    'category_code' => $row->category_code, 'unit_weight' => (int) $row->unit_weight] : $slot;
            });
    }

    public static function villageItems(int $owner): Collection
    {
        return DB::table('user_harvest_collection as seen')->join('items as i', 'i.id', '=', 'seen.item_id')
            ->join('item_categories as c', 'c.id', '=', 'i.category_id')
            ->where('seen.user_id', $owner)->where('i.is_village_collectible', true)->orderBy('i.name')->orderBy('i.id')
            ->select('i.code', 'i.name', 'i.description', 'i.rarity', 'i.unit_weight', 'c.code as category_code')
            ->addSelect('seen.harvested_quantity as quantity')
            ->selectRaw("'village' as source, NULL as specialty")->get();
    }
}

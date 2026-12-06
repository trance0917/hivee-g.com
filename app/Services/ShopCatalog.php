<?php

namespace App\Services;

use App\Models\Item;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ShopCatalog
{
    public function packs(): Collection
    {
        return collect(config('shop.packs'))->map(function (array $terms, int $base) {
            [$yen, $percent] = $terms;

            return ['code' => (string) $base, 'amount_jpy' => $yen, 'base_coins' => $base,
                'bonus_percent' => $percent, 'bonus_coins' => intdiv($base * $percent, 100)];
        });
    }

    /** インベントリと同じく、装着済みの装備も所有数に含める。妖精が運搬中の荷物は帰着後に数える。 */
    public function productsFor(int $owner): Collection
    {
        $products = $this->products();
        $ids = $products->pluck('id');
        $stacks = DB::table('user_items')->where('user_id', $owner)->whereIn('item_id', $ids)->pluck('quantity', 'item_id');
        $gear = DB::table('equipment_instances')->where('user_id', $owner)->whereNull('carrier_id')->whereIn('item_id', $ids)
            ->groupBy('item_id')->selectRaw('item_id, COUNT(*) AS copies')->pluck('copies', 'item_id');

        return $products->map(fn ($p) => $p + ['owned_quantity' => (int) ($stacks[$p['id']] ?? 0) + (int) ($gear[$p['id']] ?? 0)]);
    }

    /** 販売対象と既定単価は商品設定、管理画面で変更した単価は品目マスタを参照する。 */
    public function priceFor(Item $item): ?int
    {
        $terms = config('shop.products')[$item->code] ?? null;
        if ($terms === null || ! in_array($item->category->code, ['equipment', 'consumable', 'other'], true)) {
            return null;
        }

        return $item->shop_price_coins ?? $terms['price'];
    }

    public function products(): Collection
    {
        $list = config('shop.products');

        return Item::query()->with(['category', 'equipmentDefinition.effects', 'equipmentDefinition.weaponType.effects'])
            ->whereIn('code', array_keys($list))
            ->get()->mapWithKeys(function (Item $item) use ($list) {
                $price = $this->priceFor($item);
                if ($price === null) {
                    return [];
                }
                $terms = $list[$item->code];
                $category = $item->category->code;

                return [$item->code => ['id' => $item->id, 'code' => $item->code, 'name' => $item->name,
                    'description' => $item->description, 'category' => $category, 'rarity' => $item->rarity, 'price' => $price,
                    'filter' => $category === 'equipment' ? $item->equipmentDefinition?->slot_code : $terms['filter'],
                    'weapon' => $item->equipmentDefinition?->weapon_type_code ? WeaponEffects::describe($item->equipmentDefinition) : null,
                    'image' => "/assets/images/items/{$category}/{$item->code}.webp"]];
            })->sortBy(fn ($product) => array_search($product['code'], array_keys($list), true));
    }
}

<?php

namespace App\Services;

use App\Models\Item;
use Illuminate\Support\Collection;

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

    public function products(): Collection
    {
        $list = config('shop.products');

        return Item::query()->with(['category', 'equipmentDefinition.effects', 'equipmentDefinition.weaponType.effects'])
            ->whereIn('code', array_keys($list))
            ->whereHas('category', fn ($query) => $query->whereIn('code', ['equipment', 'consumable', 'other']))
            ->get()->mapWithKeys(function (Item $item) use ($list) {
                $terms = $list[$item->code];
                $category = $item->category->code;

                return [$item->code => ['id' => $item->id, 'code' => $item->code, 'name' => $item->name,
                    'description' => $item->description, 'category' => $category, 'price' => $terms['price'],
                    'filter' => $category === 'equipment' ? $item->equipmentDefinition?->slot_code : $terms['filter'],
                    'weapon' => $item->equipmentDefinition?->weapon_type_code ? WeaponEffects::describe($item->equipmentDefinition) : null,
                    'image' => "/assets/images/items/{$category}/{$item->code}.webp"]];
            })->sortBy(fn ($product) => array_search($product['code'], array_keys($list), true));
    }
}

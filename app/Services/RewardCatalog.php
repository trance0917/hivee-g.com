<?php

namespace App\Services;

use App\Models\Item;
use Illuminate\Support\Collection;

/** プレゼントと祝福で、品目・効果・販売状況を同じ基準で検索する。 */
final class RewardCatalog
{
    public static function items(ShopCatalog $shop): Collection
    {
        // ショップ品を優先しつつ、価格のない収穫物・装備・討伐素材も選択可能にする。
        $items = Item::with('category:id,code,name')->orderBy('name')->orderBy('id')->get();
        LoginBonusEffects::load($items);
        $order = array_flip(array_keys(config('shop.products')));
        return $items->sortBy(fn ($item) => $order[$item->code] ?? PHP_INT_MAX)->map(fn (Item $item) => [
            'id' => $item->id, 'code' => $item->code, 'name' => $item->name, 'category' => $item->category->code,
            'kind' => $item->category->name, 'rarity' => $item->rarity, 'price' => $shop->priceFor($item),
            'description' => $item->description, 'effects' => LoginBonusEffects::describe($item),
            'image' => $item->is_village_collectible && ! is_file(public_path("assets/images/items/{$item->category->code}/{$item->code}.webp"))
                ? '/assets/images/items/shared/village-unique.svg' : null,
        ])->values();
    }
}

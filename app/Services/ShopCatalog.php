<?php

namespace App\Services;

use App\Models\Item;
use App\Services\Bosses\Catalog as BossCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ShopCatalog
{
    private const ITEM_CATEGORIES = ['equipment', 'consumable', 'other'];

    /** セット・ガチャの候補には、単品価格が未設定の品目も含む。購入時の再判定と同じ対象カテゴリに絞る。 */
    public static function rewardItems(): Builder
    {
        return Item::whereHas('category', fn ($query) => $query->whereIn('code', self::ITEM_CATEGORIES));
    }

    public static function acceptsReward(Item $item): bool
    {
        return in_array($item->category->code, self::ITEM_CATEGORIES, true);
    }

    public function packs(): Collection
    {
        return collect(config('shop.packs'))->map(function (array $terms, int $base) {
            [$yen, $percent] = $terms;

            return ['code' => (string) $base, 'amount_jpy' => $yen, 'base_coins' => $base,
                'bonus_percent' => $percent, 'bonus_coins' => intdiv($base * $percent, 100)];
        });
    }

    // 本番の商品登録と都度作成するCheckoutで、購入者に表示する名称と条件を揃える。
    public static function coinProduct(int $base, int $bonus): array
    {
        return [
            'name' => 'Hivee '.number_format($base + $bonus).' コイン（税込）',
            'description' => '基本'.number_format($base).' ＋ ボーナス'.number_format($bonus).
                '。付与日から1年間有効。カードで都度払い。決済確認後すぐに付与。購入者都合による返金は原則不可。',
        ];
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

    public function acceptsProduct(Item $item): bool
    {
        return isset(config('shop.products')[$item->code])
            && in_array($item->category->code, self::ITEM_CATEGORIES, true);
    }

    public function priceFor(Item $item): ?int
    {
        return $this->acceptsProduct($item) ? $item->shop_price_coins : null;
    }

    /** 通常販売中の品目について、10個を単品9個分で販売する。 */
    public function bulkOffer(string $code, int $singlePrice): ?array
    {
        if (! config("shop.products.{$code}.bulk", false)) {
            return null;
        }

        return ['size' => 10, 'regular_price' => 10 * $singlePrice, 'price' => 9 * $singlePrice];
    }

    public function products(): Collection
    {
        $list = config('shop.products');
        // 商品一覧と討伐時の選択画面で、同じ1個あたりの効果量を案内する。
        $supplies = BossCatalog::supplies();

        return Item::query()->with(['category', 'equipmentDefinition.effects', 'equipmentDefinition.weaponType.effects'])
            ->whereIn('code', array_keys($list))
            ->get()->mapWithKeys(function (Item $item) use ($list, $supplies) {
                $price = $this->priceFor($item);
                if ($price === null) {
                    return [];
                }
                $terms = $list[$item->code];
                $category = $item->category->code;

                return [$item->code => ['id' => $item->id, 'code' => $item->code, 'name' => $item->name,
                    'description' => $item->description, 'category' => $category, 'rarity' => $item->rarity, 'price' => $price,
                    'bulk_offer' => $this->bulkOffer($item->code, $price),
                    'boss_effect' => $supplies[$item->code]['label'] ?? null,
                    'filter' => $category === 'equipment' ? $item->equipmentDefinition?->slot_code : $terms['filter'],
                    'weapon' => $item->equipmentDefinition?->weapon_type_code ? WeaponEffects::describe($item->equipmentDefinition) : null,
                    'image' => "/assets/images/items/{$category}/{$item->code}.webp"]];
            })->sortBy(fn ($product) => array_search($product['code'], array_keys($list), true));
    }
}

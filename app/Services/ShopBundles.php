<?php

namespace App\Services;

use App\Models\ShopBundle;
use App\Models\ShopOrder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class ShopBundles
{
    public const CATEGORIES = ['equipment', 'consumable', 'other'];

    public function __construct(private ShopCatalog $catalog) {}

    /** 親行を共有ロックしてから内訳を読む。管理画面は同じ親行を排他ロックして内訳を更新する。 */
    public function offers(int $owner, ?string $purchaseCode = null, ?CarbonImmutable $at = null): Collection
    {
        $today = ($at ?? CarbonImmutable::now())->setTimezone('Asia/Tokyo')->startOfDay();
        $date = $today->toDateString();
        $bundles = ShopBundle::with(['items' => fn ($q) => $q->when($purchaseCode !== null, fn ($items) => $items->sharedLock()),
            'items.category'])->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $date))
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date))
            ->when($purchaseCode !== null, fn ($q) => $q->where('code', $purchaseCode)->sharedLock())
            ->orderBy('id')->get();
        if ($bundles->isEmpty()) {
            return collect();
        }
        $counts = ShopOrder::where('user_id', $owner)->where('kind', 'bundle')->where('status', 'completed')
            ->where(function ($query) use ($bundles) {
                foreach ($bundles as $bundle) {
                    $query->orWhere(function ($period) use ($bundle) {
                        $period->where('product_code', $bundle->code);
                        if ($bundle->starts_on) {
                            $start = CarbonImmutable::parse($bundle->starts_on, 'Asia/Tokyo')->setTimezone(config('app.timezone'));
                            $period->where('completed_at', '>=', $start);
                        }
                    });
                }
            })->groupBy('product_code')->selectRaw('product_code, SUM(quantity) AS bought')->pluck('bought', 'product_code');

        return $bundles->map(function (ShopBundle $bundle) use ($counts, $today) {
            if ($bundle->items->isEmpty()) {
                return null;
            }
            $contents = [];
            $retail = 0;
            foreach ($bundle->items as $item) {
                if (!in_array($item->category->code, self::CATEGORIES, true) || $item->code === 'arca' || $item->pivot->quantity < 1) {
                    return null;
                }
                $quantity = (int) $item->pivot->quantity;
                $unit = $this->catalog->priceFor($item);
                $retail = $retail !== null && $unit !== null ? $retail + $quantity * $unit : null;
                $contents[] = ['id' => $item->id, 'code' => $item->code, 'name' => $item->name,
                    'category' => $item->category->code, 'rarity' => $item->rarity, 'quantity' => $quantity];
            }
            $note = $bundle->note;
            if ($note !== null && str_contains($note, '{savings}')) {
                $note = $retail !== null && $retail > $bundle->price
                    ? str_replace('{savings}', number_format($retail - $bundle->price), $note) : null;
            }
            $terms = ['code' => $bundle->code, 'name' => $bundle->name, 'price' => $bundle->price, 'note' => $note,
                'starts_on' => $bundle->starts_on, 'ends_on' => $bundle->ends_on, 'purchase_limit' => $bundle->purchase_limit,
                'contents' => $contents];
            return $terms + ['quote' => hash('sha256', json_encode($terms, JSON_THROW_ON_ERROR)),
                'image' => '/assets/images/shop/bundles/'.$bundle->code.'.webp',
                'remaining' => $bundle->purchase_limit === null ? null : max(0, $bundle->purchase_limit - ($counts[$bundle->code] ?? 0)),
                'days_left' => $bundle->ends_on ? 1 + (int) $today->diffInDays(CarbonImmutable::parse($bundle->ends_on, 'Asia/Tokyo')) : null];
        })->filter()->values();
    }

    /** 所有者をロックした注文取引の中で、表示した内容を照合して全品を配布する。 */
    public function purchase(int $owner, array $intent, int $balance, CarbonImmutable $at): array
    {
        $offer = $this->offers($owner, $intent['code'], $at)->first();
        if (!$offer || $offer['price'] !== $intent['unit_coins'] || $offer['quote'] !== $intent['quote'] || $intent['quantity'] !== 1) {
            throw ValidationException::withMessages(['code' => '販売内容が変わりました。セット品を選び直してください。']);
        }
        if ($offer['remaining'] === 0) {
            throw ValidationException::withMessages(['quantity' => 'このセットの購入上限に達しています。']);
        }
        if ($balance < $offer['price']) {
            throw ValidationException::withMessages(['balance' => 'コインが足りません。']);
        }
        $count = array_sum(array_column($offer['contents'], 'quantity'));
        if (WarehouseStock::used($owner) + $count > WarehouseStock::capacity($owner)) {
            throw ValidationException::withMessages(['quantity' => "受け取りには倉庫に{$count}個分の空きが必要です。"]);
        }
        foreach ($offer['contents'] as $item) {
            WarehouseStock::change($owner, $item['id'], $item['quantity']);
        }
        return ['provider' => 'wallet', 'product_name' => $offer['name'], 'unit_coins' => $offer['price'],
            'bundle_details' => ['contents' => $offer['contents'], 'note' => $offer['note'], 'quote' => $offer['quote']]];
    }
}

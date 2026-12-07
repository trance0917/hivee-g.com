<?php

namespace App\Services;

use App\Models\Item;
use App\Models\ShopCoinEntry;
use App\Models\ShopOrder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ShopCheckout
{
    public function __construct(private ShopCatalog $catalog, private ShopFairies $fairies, private ShopBundles $bundles, private ShopGachas $gachas) {}

    public function balances(int $userId): array
    {
        // 所有者と連番の索引で最後の仕訳を読む。別通貨のアルカは倉庫の品目として扱う。
        $entry = ShopCoinEntry::where('user_id', $userId)->latest('id')->first(['balance_after', 'paid_balance_after']);
        return ['balance' => (int) $entry?->balance_after, 'paid_balance' => (int) $entry?->paid_balance_after];
    }

    public function balance(int $userId): int
    {
        return $this->balances($userId)['balance'];
    }

    public function purchase(int $userId, array $intent): ShopOrder
    {
        return DB::transaction(function () use ($userId, $intent) {
            // 残高が0で仕訳がまだ無い初回でも直列化できる。収穫処理とも所有者ロックの順序を合わせる。
            $user = User::query()->lockForUpdate()->findOrFail($userId);
            $order = ShopOrder::where('user_id', $userId)->where('reference', $intent['reference'])->first();
            if ($order) {
                abort_unless($order->kind === $intent['kind'] && $order->product_code === $intent['code']
                    && (int) $order->quantity === $intent['quantity']
                    && ($intent['kind'] === 'topup' || (int) $order->unit_coins === $intent['unit_coins'])
                    && ($intent['kind'] !== 'bundle' || $order->bundle_details['quote'] === $intent['quote'])
                    && ($intent['kind'] !== 'gacha' || $order->gacha_details['quote'] === $intent['quote']),
                    409, 'この取引番号は別の注文に使用されています。');

                return $order->load('entry');
            }

            $now = CarbonImmutable::now();
            ['balance' => $balance, 'paid_balance' => $paid] = $this->balances($userId);
            if ($intent['kind'] === 'topup') {
                if (! config('shop.mock_payments')) {
                    throw ValidationException::withMessages(['payment' => '現在コインの購入を停止しています。'])->status(503);
                }
                $pack = $this->catalog->packs()->get($intent['code']);
                if (! $pack || $intent['quantity'] !== 1) {
                    throw ValidationException::withMessages(['code' => 'コインプランを選び直してください。']);
                }
                $terms = ['provider' => 'mock', 'product_name' => $pack['base_coins'].'コインパック',
                    'amount_jpy' => $pack['amount_jpy'], 'base_coins' => $pack['base_coins'],
                    'bonus_percent' => $pack['bonus_percent'], 'bonus_coins' => $pack['bonus_coins']];
                $delta = $pack['base_coins'] + $pack['bonus_coins'];
                $paid += $delta;
            } elseif ($intent['kind'] === 'gacha') {
                [$cost, $terms] = $this->gachas->draw($userId, $intent, $paid, $now);
                $delta = -$cost;
                $paid -= $cost;
            } elseif ($intent['kind'] === 'bundle') {
                $terms = $this->bundles->purchase($userId, $intent, $balance, $now);
                $delta = -$terms['unit_coins'];
            } elseif ($intent['kind'] === 'fairy') {
                $terms = $this->fairies->reserve($user, $intent, $balance);
                $delta = -$terms['unit_coins'];
            } else {
                $item = Item::with('category')->where('code', $intent['code'])->sharedLock()->first();
                $price = $item ? $this->catalog->priceFor($item) : null;
                if ($price === null || $price !== $intent['unit_coins']) {
                    throw ValidationException::withMessages(['code' => '販売内容が変わりました。商品一覧でご確認ください。']);
                }
                $delta = -$price * $intent['quantity'];
                $name = $item->name;
                if ($intent['kind'] === 'bulk') {
                    $offer = $this->catalog->bulkOffer($item->code, $price);
                    if (!$offer || $intent['quantity'] % $offer['size'] !== 0) {
                        throw ValidationException::withMessages(['quantity' => 'この商品は指定の数量でまとめ買いできません。']);
                    }
                    $delta = -intdiv($intent['quantity'], $offer['size']) * $offer['price'];
                    $name .= '×'.$offer['size'];
                }
                if ($balance + $delta < 0) {
                    throw ValidationException::withMessages(['balance' => 'コインが足りません。']);
                }
                $this->deliver($userId, $item->id, $intent['quantity']);
                $terms = ['provider' => 'wallet', 'product_name' => $name, 'unit_coins' => $price];
            }
            // 模擬決済の確定・在庫・仕訳を一括保存。外部決済への移行時は外部通信をロックの外で行う。
            $order = ShopOrder::forceCreate($terms + ['user_id' => $userId, 'reference' => $intent['reference'],
                'kind' => $intent['kind'], 'status' => 'completed', 'product_code' => $intent['code'],
                'quantity' => $intent['quantity'], 'created_at' => $now, 'completed_at' => $now]);
            ShopCoinEntry::forceCreate(['order_id' => $order->id, 'user_id' => $userId, 'delta' => $delta,
                'balance_after' => $balance + $delta, 'paid_balance_after' => min($paid, $balance + $delta), 'created_at' => $now]);

            return $order->refresh()->load('entry');
        }, 3);
    }

    private function deliver(int $userId, int $itemId, int $quantity): void
    {
        $countsTowardCapacity = DB::table('items')->where('id', $itemId)->value('code') !== 'arca';
        $limit = WarehouseStock::capacity($userId);
        if ($countsTowardCapacity && WarehouseStock::used($userId) + $quantity > $limit) {
            throw ValidationException::withMessages(['quantity' => '購入すると倉庫の上限を超えます。']);
        }
        WarehouseStock::change($userId, $itemId, $quantity);
    }
}

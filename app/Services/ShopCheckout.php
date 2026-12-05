<?php

namespace App\Services;

use App\Models\ShopCoinEntry;
use App\Models\ShopOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ShopCheckout
{
    public function __construct(private ShopCatalog $catalog, private ShopFairies $fairies) {}

    public function balance(int $userId): int
    {
        // 所有者と連番の索引で最後の仕訳を読む。別通貨のアルカは倉庫の品目として扱う。
        return (int) ShopCoinEntry::where('user_id', $userId)->latest('id')->value('balance_after');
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
                    && ($intent['kind'] === 'topup' || (int) $order->unit_coins === $intent['unit_coins']),
                    409, 'この取引番号は別の注文に使用されています。');

                return $order->load('entry');
            }

            $balance = $this->balance($userId);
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
            } elseif ($intent['kind'] === 'fairy') {
                $terms = $this->fairies->reserve($user, $intent, $balance);
                $delta = -$terms['unit_coins'];
            } else {
                $product = $this->catalog->products()->get($intent['code']);
                if (! $product || $product['price'] !== $intent['unit_coins']) {
                    throw ValidationException::withMessages(['code' => '販売内容が変わりました。商品一覧でご確認ください。']);
                }
                $delta = -$product['price'] * $intent['quantity'];
                if ($balance + $delta < 0) {
                    throw ValidationException::withMessages(['balance' => 'コインが足りません。']);
                }
                $this->deliver($userId, $product['id'], $intent['quantity']);
                $terms = ['provider' => 'wallet', 'product_name' => $product['name'], 'unit_coins' => $product['price']];
            }
            // 模擬決済の確定・在庫・仕訳を一括保存。外部決済への移行時は外部通信をロックの外で行う。
            $now = now();
            $order = ShopOrder::forceCreate($terms + ['user_id' => $userId, 'reference' => $intent['reference'],
                'kind' => $intent['kind'], 'status' => 'completed', 'product_code' => $intent['code'],
                'quantity' => $intent['quantity'], 'created_at' => $now, 'completed_at' => $now]);
            ShopCoinEntry::forceCreate(['order_id' => $order->id, 'user_id' => $userId, 'delta' => $delta,
                'balance_after' => $balance + $delta, 'created_at' => $now]);

            return $order->refresh()->load('entry');
        }, 3);
    }

    private function deliver(int $userId, int $itemId, int $quantity): void
    {
        $stock = DB::table('user_items')->where('user_id', $userId);
        $limit = 200 + DB::table('user_inventory_expansions')->where('user_id', $userId)->sum('added_quantity');
        if ($stock->sum('quantity') + $quantity > $limit) {
            throw ValidationException::withMessages(['quantity' => '購入すると倉庫の上限を超えます。']);
        }
        $quantity += (int) $stock->where('item_id', $itemId)->value('quantity');
        DB::table('user_items')->updateOrInsert(['user_id' => $userId, 'item_id' => $itemId], ['quantity' => $quantity]);
    }
}

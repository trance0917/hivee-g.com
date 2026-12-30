<?php

namespace App\Services;

use App\Models\ShopCoinEntry;
use App\Models\ShopOrder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ShopWallet
{
    // すべての書き込みはユーザー行をロックした同じトランザクションで実行する。
    private static function open(int $owner)
    {
        return DB::table('shop_coin_lots')->where('user_id', $owner)->whereNull('closed_at')
            ->orderBy('expires_at')->orderBy('id');
    }

    public static function amounts(int $owner, CarbonImmutable $now): array
    {
        $last = ShopCoinEntry::where('user_id', $owner)->latest('id')->first();
        $total = (int) $last?->balance_after;
        $paid = (int) $last?->paid_balance_after;
        // 定期処理が遅れていても購入・ガチャで期限切れ残高を使わせない。
        $due = self::open($owner)->where('expires_at', '<=', $now)->lockForUpdate()->get();
        if ($due->isNotEmpty()) {
            $amount = $due->sum('remaining');
            throw_if($amount > $paid, \LogicException::class, '有料残高の照合に失敗しました。');
            $order = ShopOrder::forceCreate([
                'user_id' => $owner, 'reference' => Str::uuid()->toString(), 'kind' => 'expiry',
                'status' => 'completed', 'provider' => 'wallet', 'product_code' => 'expiry',
                'product_name' => '有効期限切れ', 'quantity' => 1, 'created_at' => $now, 'completed_at' => $now,
            ]);
            // 期限対象の購入分だけを両残高から減らす。
            $total -= $amount;
            $paid -= $amount;
            self::record($order, -$amount, $total, $paid, $now);
            foreach ($due as $lot) {
                self::allocate($order, $lot, $lot->remaining, $now);
            }
        }

        return ['balance' => $total, 'paid_balance' => $paid];
    }

    public static function overview(int $owner): array
    {
        return DB::transaction(function () use ($owner) {
            User::whereKey($owner)->lockForUpdate()->firstOrFail();
            $amounts = self::amounts($owner, CarbonImmutable::now());
            $lots = self::open($owner)->get(['remaining', 'expires_at']);

            return $amounts + ['lots' => $lots, 'legacy_paid' => $amounts['paid_balance'] - $lots->sum('remaining')];
        }, 3);
    }

    /** 受取処理のユーザーロック内で記帳。購入ロットも有料残高も増やさない。 */
    public static function gift(int $owner, string $delivery, string $title, int $coins): void
    {
        $now = CarbonImmutable::now();
        $before = self::amounts($owner, $now);
        $order = ShopOrder::forceCreate([
            'user_id' => $owner, 'reference' => (string) Str::uuid(), 'kind' => 'gift',
            'provider' => 'operator', 'status' => 'completed', 'product_code' => $delivery,
            'product_name' => '無償コイン・'.$title, 'quantity' => 1,
            'created_at' => $now, 'completed_at' => $now,
        ]);
        self::record($order, $coins, $before['balance'] + $coins, $before['paid_balance'], $now);
    }

    public static function purchase(ShopOrder $order, array $before, int $delta, int $paidAfter, CarbonImmutable $now): void
    {
        self::record($order, $delta, $before['balance'] + $delta, $paidAfter, $now);
        if ($delta > 0) {
            DB::table('shop_coin_lots')->insert(['user_id' => $order->user_id, 'order_id' => $order->id,
                'remaining' => $delta, 'expires_at' => $now->addYearNoOverflow()]);

            return;
        }
        // 通常は無償を優先し、ガチャは有料分だけ。期限なしの移行残高は最後に使う。
        $spend = $before['paid_balance'] - $paidAfter;
        if ($spend > 0) {
            foreach (self::open($order->user_id)->lockForUpdate()->get() as $lot) {
                $used = min($spend, $lot->remaining);
                self::allocate($order, $lot, $used, $now);
                $spend -= $used;
                if (! $spend) {
                    break;
                }
            }
        }
    }

    private static function record(ShopOrder $order, int $delta, int $total, int $paid, CarbonImmutable $now): void
    {
        ShopCoinEntry::forceCreate(['order_id' => $order->id, 'user_id' => $order->user_id, 'delta' => $delta,
            'balance_after' => $total, 'paid_balance_after' => $paid, 'created_at' => $now]);
    }

    private static function allocate(ShopOrder $order, object $lot, int $used, CarbonImmutable $now): void
    {
        $left = $lot->remaining - $used;
        DB::table('shop_coin_lots')->where('id', $lot->id)->update([
            'remaining' => $left, 'closed_at' => $left ? null : $now,
        ]);
        DB::table('shop_coin_allocations')->insert(['lot_id' => $lot->id, 'order_id' => $order->id, 'quantity' => $used]);
    }

    // 毎分の上限は100行。全員分の走査を避け、次回は未処理の期限から続ける。
    public static function expireDue(): void
    {
        $owners = DB::table('shop_coin_lots')->whereNull('closed_at')->where('expires_at', '<=', now())
            ->whereNotNull('user_id')->orderBy('expires_at')->limit(100)->pluck('user_id')->unique();
        foreach ($owners as $owner) {
            DB::transaction(function () use ($owner) {
                if (User::withTrashed()->whereKey($owner)->lockForUpdate()->first()) {
                    self::amounts($owner, CarbonImmutable::now());
                }
            }, 3);
        }
    }
}

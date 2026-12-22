<?php

namespace App\Services;

use App\Models\ShopOrder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;

class StripeCheckout
{
    public static function live(): bool
    {
        return str_starts_with((string) config('shop.stripe.secret'), 'sk_live_');
    }

    public static function mock(): bool
    {
        // 本番は設定ミスがあっても即時付与へ切り替えない。
        return app()->environment('local', 'testing') && config('shop.mock_payments') && ! config('shop.stripe.enabled');
    }

    public static function enabled(): bool
    {
        return config('shop.stripe.enabled') && filled(config('shop.stripe.webhook'))
            && (self::live() || str_starts_with((string) config('shop.stripe.secret'), 'sk_test_'))
            && (! app()->isProduction() || (self::live() && str_starts_with(config('app.url'), 'https://')));
    }

    // 注文時の条件で価格を固定する。切替前の再送と本番にはサンドボックスの価格IDを渡さない。
    public static function sandboxPrice(int $base, int $yen, int $bonus, int $createdAt): ?string
    {
        $from = config('shop.stripe.sandbox_catalog_from');
        if (blank($from) || ! app()->environment('local', 'testing')
            || ! str_starts_with((string) config('shop.stripe.secret'), 'sk_test_')) {
            return null;
        }

        abort_unless(ctype_digit((string) $from) && (int) $from > 0, 503, '決済開始日時の設定を確認してください。');
        if ($createdAt < (int) $from) {
            return null;
        }

        // プランの改定漏れがあれば自動税計算のない決済に切り替えず、注文を止める。
        $price = config('shop.stripe.sandbox_prices')["{$base}:{$yen}:{$bonus}"] ?? null;
        abort_unless(is_string($price) && str_starts_with($price, 'price_'), 503, 'このプランの決済価格を確認できません。');

        return $price;
    }

    // Stripeが同じキーを保持する期間を超えた注文には、新しいセッションを発行しない。
    public function start(ShopOrder $order): ShopOrder
    {
        abort_unless(self::enabled() && (bool) $order->stripe_live === self::live(), 503, '決済受付を停止しています。');
        abort_if(! $order->provider_reference && $order->created_at->addHours(23)->isPast(), 409, '注文期限が過ぎました。購入履歴をご確認ください。');

        return $this->syncSession($order, true);
    }

    /** 決済から戻った時点で通知が未着なら、保存されたセッションだけを照合する。 */
    public function verify(ShopOrder $order): ShopOrder
    {
        if ($order->status !== 'pending' || ! self::enabled() || (bool) $order->stripe_live !== self::live()) {
            return $order;
        }

        // 作成の応答が途切れた注文は、自動照会ではセッションを作らず本人の再試行を待つ。
        if (! $order->provider_reference) {
            return $order->setAttribute('can_resume', $order->created_at->addHours(23)->isFuture());
        }

        return $this->syncSession($order, false);
    }

    private function syncSession(ShopOrder $order, bool $startPayment): ShopOrder
    {
        try {
            $session = $this->session($order);
        } catch (ApiErrorException $error) {
            report($error);
            abort(503, '決済の状態を取得できませんでした。購入履歴から同じ注文を再確認してください。');
        }
        // 本人が再開した注文と異なる決済を更新しない。自動照会でも同じ照合を通す。
        abort_unless(($session['metadata']['hivee_order'] ?? '') === (string) $order->id
            && ($session['metadata']['hivee_user'] ?? '') === (string) $order->user_id, 409);
        $updated = $this->reconcile($session);
        abort_unless($updated->is($order), 409);
        if ($updated->status === 'pending' && $session['status'] === 'open' && $session['payment_status'] === 'unpaid') {
            // 確認だけの応答には決済先URLを含めない。処理中や支払い済みなら再開の案内も出さない。
            if (! $startPayment) {
                return $updated->setAttribute('can_resume', true);
            }
            $url = $session['url'] ?? '';
            abort_unless(str_starts_with($url, 'https://checkout.stripe.com/'), 502);
            // 再開用URLは明示的に本人が支払いを開始したときだけ返し、DB・履歴には残さない。
            $updated->setAttribute('checkout_url', $url);
        }

        return $updated;
    }

    protected function session(ShopOrder $order): array
    {
        $sessions = (new StripeClient(config('shop.stripe.secret')))->checkout->sessions;
        if ($order->provider_reference) {
            return $sessions->retrieve($order->provider_reference)->toArray();
        }

        return $sessions->create($this->sessionParameters($order), [
            'idempotency_key' => 'hivee-'.$order->id.'-'.$order->reference,
        ])->toArray();
    }

    // 外部通信と分け、送信する価格・通貨・税計算の条件をテストできるようにする。
    protected function sessionParameters(ShopOrder $order): array
    {
        $url = rtrim(config('app.url'), '/').'/world?shop_order='.$order->reference;
        $account = (string) $order->user_id;
        $params = [
            'mode' => 'payment', 'locale' => 'ja',
            'success_url' => $url, 'cancel_url' => $url,
            'client_reference_id' => $order->reference,
            'metadata' => ['hivee_order' => (string) $order->id, 'hivee_user' => $account],
        ];
        $price = $order->stripe_live ? null : self::sandboxPrice(
            $order->base_coins, $order->amount_jpy, $order->bonus_coins, $order->created_at->getTimestamp()
        );
        if ($price !== null) {
            // 登録済みの税込JPY価格を使用し、購入地の通貨への変換で金額照合が崩れないようにする。
            return $params + [
                'allowed_payment_method_types' => ['card'],
                'line_items' => [['quantity' => 1, 'price' => $price]],
                'automatic_tax' => ['enabled' => true],
                'adaptive_pricing' => ['enabled' => false],
            ];
        }

        $description = '基本'.number_format($order->base_coins).' ＋ ボーナス'.number_format($order->bonus_coins).
            '。付与日から1年間有効。カードで都度払い。決済確認後すぐに付与。購入者都合による返金は原則不可。';

        return $params + [
            'payment_method_types' => ['card'],
            'line_items' => [['quantity' => 1, 'price_data' => [
                'currency' => 'jpy', 'unit_amount' => $order->amount_jpy,
                'product_data' => [
                    'name' => 'Hivee '.number_format($order->base_coins + $order->bonus_coins).' コイン（税込）',
                    'description' => $description,
                ],
            ]]],
        ];
    }

    // 呼び出し元は署名検証済みWebhookと、サーバーからStripeへ照会した応答に限定する。
    public function reconcile(array $session): ShopOrder
    {
        $id = $session['metadata']['hivee_order'] ?? null;
        $owner = $session['metadata']['hivee_user'] ?? null;
        abort_unless($id && $owner && ($session['object'] ?? null) === 'checkout.session', 400);

        return DB::transaction(function () use ($session, $id, $owner) {
            // 退会後に届いた入金も旧アカウントの取引として記録する。登録し直したユーザーに渡さない。
            User::withTrashed()->lockForUpdate()->findOrFail($owner);
            $order = ShopOrder::where('user_id', $owner)->where('provider', 'stripe')->where('kind', 'topup')
                ->lockForUpdate()->findOrFail($id);
            abort_unless(($session['mode'] ?? null) === 'payment' && ($session['currency'] ?? null) === 'jpy'
                && ($session['livemode'] ?? null) === (bool) $order->stripe_live
                && ($session['client_reference_id'] ?? null) === $order->reference
                && ($session['amount_total'] ?? null) === (int) $order->amount_jpy
                && str_starts_with($session['id'] ?? '', 'cs_')
                && (! $order->provider_reference || $order->provider_reference === $session['id']), 409, '注文内容が一致しません。');
            if ($order->status === 'completed') {
                return $order->load('entry');
            }
            $order->provider_reference = $session['id'];
            if (($session['status'] ?? '') === 'complete' && ($session['payment_status'] ?? '') === 'paid') {
                abort_unless(str_starts_with($session['payment_intent'] ?? '', 'pi_'), 409);
                $now = CarbonImmutable::now();
                $before = ShopWallet::amounts($owner, $now);
                $delta = $order->base_coins + $order->bonus_coins;
                $order->payment_intent = $session['payment_intent'];
                $order->status = 'completed';
                $order->completed_at = $now;
                ShopWallet::purchase($order, $before, $delta, $before['paid_balance'] + $delta, $now);
            } elseif (($session['status'] ?? '') === 'expired') {
                $order->status = 'cancelled';
            }
            $order->save();

            return $order->load('entry');
        }, 3);
    }
}

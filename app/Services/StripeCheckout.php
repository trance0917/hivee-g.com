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

    // Stripeが同じキーを保持する期間を超えた注文には、新しいセッションを発行しない。
    public function start(ShopOrder $order): ShopOrder
    {
        abort_unless(self::enabled() && (bool) $order->stripe_live === self::live(), 503, '決済受付を停止しています。');
        abort_if(! $order->provider_reference && $order->created_at->addHours(23)->isPast(), 409, '注文期限が過ぎました。購入履歴をご確認ください。');
        try {
            $session = $this->session($order);
        } catch (ApiErrorException $error) {
            report($error);
            abort(503, '決済の状態を取得できませんでした。購入履歴から同じ注文を再確認してください。');
        }
        // 本人が再開した注文と異なる決済を更新しない。
        abort_unless(($session['metadata']['hivee_order'] ?? '') === (string) $order->id, 409);
        $updated = $this->reconcile($session);
        abort_unless($updated->is($order), 409);
        if ($updated->status === 'pending' && $session['status'] === 'open') {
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
        $url = rtrim(config('app.url'), '/').'/world?shop_order='.$order->reference;
        $account = (string) $order->user_id;
        $description = '基本'.number_format($order->base_coins).' ＋ ボーナス'.number_format($order->bonus_coins).
            '。付与日から1年間有効。カードで都度払い。決済確認後すぐに付与。購入者都合による返金は原則不可。';

        return $sessions->create([
            'mode' => 'payment', 'payment_method_types' => ['card'], 'locale' => 'ja',
            'success_url' => $url, 'cancel_url' => $url,
            'client_reference_id' => $order->reference,
            'metadata' => ['hivee_order' => (string) $order->id, 'hivee_user' => $account],
            'line_items' => [['quantity' => 1, 'price_data' => [
                'currency' => 'jpy', 'unit_amount' => $order->amount_jpy,
                'product_data' => [
                    'name' => 'Hivee '.number_format($order->base_coins + $order->bonus_coins).' コイン（税込）',
                    'description' => $description,
                ],
            ]]],
        ], ['idempotency_key' => 'hivee-'.$order->id.'-'.$order->reference])->toArray();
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

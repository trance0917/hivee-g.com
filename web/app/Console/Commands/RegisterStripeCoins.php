<?php

namespace App\Console\Commands;

use App\Services\ShopCatalog;
use App\Services\StripeCheckout;
use Illuminate\Console\Command;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;

final class RegisterStripeCoins extends Command
{
    protected $signature = 'shop:stripe-coins {--apply : 確認後に不足分を本番へ登録する}';

    protected $description = 'Hivee本番のStripeコイン商品・税込価格を確認し、不足分だけ登録';

    // 本番鍵でも別サービスのアカウントなら書き込まない。IDは公開識別子で、鍵は設定からのみ取得する。
    private const ACCOUNT = 'acct_1Uod8C2X5mAYcJI5';

    public function handle(ShopCatalog $catalog): int
    {
        $secret = (string) config('shop.stripe.secret');
        // 購入受付の停止中でも商品を準備できるよう、決済処理と本番鍵の判定だけを共有する。
        if (! app()->isProduction() || ! StripeCheckout::live()) {
            $this->error('APP_ENV=production と本番用 STRIPE_SECRET_KEY が必要です。設定キャッシュも確認してください。');

            return self::FAILURE;
        }

        try {
            $stripe = new StripeClient($secret);
            if ($stripe->accounts->retrieve()->id !== self::ACCOUNT) {
                $this->error('Hivee本番とは異なるStripeアカウントです。登録を中止しました。');

                return self::FAILURE;
            }

            // 非公開・無効化済みも含めて全件確認し、条件の違う既存商品を上書き・再作成しない。
            $products = $stripe->products->all(['limit' => 100, 'expand' => ['data.default_price']]);
            $existing = collect($products->autoPagingIterator())->map(fn ($product) => $product->toArray());
            $missing = [];
            $prices = [];
            $rows = [];
            foreach ($catalog->packs() as $pack) {
                $key = "{$pack['base_coins']}:{$pack['amount_jpy']}:{$pack['bonus_coins']}";
                $spec = $this->product($pack);
                $matches = $existing->filter(fn ($item) => $item['id'] === $spec['id']
                    || $item['name'] === $spec['name']
                    || ($item['metadata']['base_coins'] ?? null) === $spec['metadata']['base_coins']);
                if ($matches->isEmpty()) {
                    $missing[$key] = $spec;
                } elseif ($matches->count() === 1 && $this->matches($matches->first(), $spec)) {
                    $prices[$key] = $matches->first()['default_price']['id'];
                } else {
                    $this->error("{$spec['name']} に重複または設定の相違があります。既存商品を確認してください。");

                    return self::FAILURE;
                }

                $rows[] = [$spec['name'], number_format($pack['amount_jpy']), $prices[$key] ?? '新規登録予定'];
            }

            $this->info('Hivee 本番 '.self::ACCOUNT.' / 単発・内税 / txcd_10000000');
            $this->table(['商品', '税込円', 'Price ID'], $rows);
            if ($missing && ! $this->option('apply')) {
                $this->info('確認のみ。新規登録予定 '.count($missing).' 件。登録するには --apply を指定してください。');

                return self::SUCCESS;
            }

            if ($missing && ! $this->confirm('本番に '.count($missing).' 件の商品と価格を登録しますか？')) {
                $this->warn('登録を中止しました。');

                return self::FAILURE;
            }

            // 商品と単発価格を同時に登録する。固定商品IDと冪等キーで同時実行・通信断後の再試行にも備える。
            foreach ($missing as $key => $spec) {
                $created = $stripe->products->create($spec + ['expand' => ['default_price']], [
                    'idempotency_key' => 'register-'.$spec['id'],
                ])->toArray();
                if (! $this->matches($created, $spec)) {
                    $this->error("{$spec['name']} の登録結果を確認できません。再度、確認のみ実行してください。");

                    return self::FAILURE;
                }
                $prices[$key] = $created['default_price']['id'];
                $this->line("登録済み {$spec['name']} {$prices[$key]}");
            }

            $this->info('全'.count($prices).'件を確認しました。本番Price ID一覧（基本数:税込円:ボーナス数）。');
            $this->line(json_encode($prices, JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (ApiErrorException $error) {
            // Stripeのエラー本文には鍵の断片が含まれる場合があるため、照会に必要な情報のみに絞る。
            $this->error('Stripe APIエラー HTTP '.($error->getHttpStatus() ?? '-').' / Request ID '.($error->getRequestId() ?? '-'));
            $this->warn('接続・権限とStripeのログを確認し、--apply なしで登録状況を再確認してください。');

            return self::FAILURE;
        }
    }

    private function product(array $pack): array
    {
        // サンドボックスと同じ表示・内税条件を使い、金額と切り捨て後のボーナスはショップの計算に従う。
        $base = $pack['base_coins'];
        $bonus = $pack['bonus_coins'];
        $yen = $pack['amount_jpy'];

        return ShopCatalog::coinProduct($base, $bonus) + [
            'id' => "hivee_coins_{$base}_{$yen}_{$bonus}",
            'metadata' => ['base_coins' => (string) $base, 'bonus_coins' => (string) $bonus],
            'tax_code' => 'txcd_10000000',
            'default_price_data' => ['currency' => 'jpy', 'unit_amount' => $yen, 'tax_behavior' => 'inclusive'],
        ];
    }

    private function matches(array $product, array $spec): bool
    {
        // 自動発番された既存IDも、商品とデフォルト価格が同じ条件で有効ならそのまま使える。
        $price = $product['default_price'] ?? null;

        return $product['livemode'] && $product['active']
            && $product['name'] === $spec['name'] && $product['description'] === $spec['description']
            && $product['tax_code'] === $spec['tax_code']
            && ($product['metadata']['base_coins'] ?? null) === $spec['metadata']['base_coins']
            && ($product['metadata']['bonus_coins'] ?? null) === $spec['metadata']['bonus_coins']
            && is_array($price) && $price['livemode'] && $price['active'] && $price['product'] === $product['id']
            && $price['type'] === 'one_time' && $price['currency'] === 'jpy' && $price['tax_behavior'] === 'inclusive'
            && $price['unit_amount'] === $spec['default_price_data']['unit_amount']
            && empty($price['transform_quantity']) && str_starts_with($price['id'], 'price_');
    }
}

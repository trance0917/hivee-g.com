<?php

namespace Tests\Unit;

use App\Models\ShopOrder;
use App\Services\ShopCatalog;
use App\Services\StripeCheckout;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class StripeCheckoutTest extends TestCase
{
    private const CUTOVER = 1_800_000_000;

    protected function setUp(): void
    {
        parent::setUp();

        // 実際の環境変数に依存せず、切替時刻は.envと同じ文字列で渡す。
        config([
            'shop.stripe.secret' => 'sk_test_fixture',
            'shop.stripe.sandbox_catalog_from' => (string) self::CUTOVER,
        ]);
    }

    public function test_production_accepts_only_live_server_keys(): void
    {
        // 本番の受付と注文モードの判定が一致し、公開鍵やテスト鍵では購入できないこと。
        $this->app['env'] = 'production';
        config(['app.url' => 'https://hivee-g.com/', 'shop.stripe.enabled' => true, 'shop.stripe.webhook' => 'whsec_fixture']);
        foreach (['sk_live_fixture' => true, 'rk_live_fixture' => true, 'pk_live_fixture' => false,
            'sk_test_fixture' => false, 'rk_test_fixture' => false, 'rk_live' => false, '' => false] as $key => $expected) {
            config(['shop.stripe.secret' => $key]);
            $this->assertSame($expected, StripeCheckout::live(), $key);
            $this->assertSame($expected, StripeCheckout::enabled(), $key);
        }
    }

    public function test_restricted_live_key_still_requires_https_webhook_and_sales_switch(): void
    {
        // 制限付き鍵でも従来の販売開始条件を一つずつ検証する。
        $this->app['env'] = 'production';
        $settings = ['app.url' => 'https://hivee-g.com/', 'shop.stripe.enabled' => true,
            'shop.stripe.secret' => 'rk_live_fixture', 'shop.stripe.webhook' => 'whsec_fixture'];
        foreach (['app.url' => 'http://hivee-g.com/', 'shop.stripe.webhook' => '', 'shop.stripe.enabled' => false] as $key => $value) {
            config([$key => $value] + $settings);
            $this->assertFalse(StripeCheckout::enabled(), $key);
        }
    }

    public function test_all_packs_use_distinct_sandbox_prices_and_automatic_tax(): void
    {
        $packs = (new ShopCatalog)->packs();
        $prices = config('shop.stripe.sandbox_prices');
        // 旧注文の価格が残っていても、販売中の全プランが別々の価格に対応すること。
        $this->assertCount(10, $packs);
        $this->assertCount(count($prices), array_unique($prices));

        // 切替の瞬間とその後を確認し、注文と購入者を照合する情報も維持する。
        foreach (['testing' => 0, 'local' => 1] as $environment => $offset) {
            $this->app['env'] = $environment;
            foreach ($packs as $pack) {
                $order = $this->order($pack, self::CUTOVER + $offset);
                $key = "{$order->base_coins}:{$order->amount_jpy}:{$order->bonus_coins}";
                $this->assertArrayHasKey($key, $prices);
                $this->assertMatchesRegularExpression('/^price_[a-zA-Z0-9]+$/', $prices[$key]);
                $params = $this->parameters($order);
                $this->assertSame('payment', $params['mode']);
                $this->assertSame(['card'], $params['allowed_payment_method_types']);
                $this->assertArrayNotHasKey('payment_method_types', $params);
                $this->assertTrue($params['automatic_tax']['enabled']);
                $this->assertFalse($params['adaptive_pricing']['enabled']);
                $this->assertSame($order->reference, $params['client_reference_id']);
                $this->assertSame((string) $order->id, $params['metadata']['hivee_order']);
                $this->assertSame((string) $order->user_id, $params['metadata']['hivee_user']);
                $this->assertCount(1, $params['line_items']);
                $line = $params['line_items'][0];
                $this->assertSame(1, $line['quantity']);
                $this->assertSame($prices[$key], $line['price']);
                $this->assertArrayNotHasKey('price_data', $line);
            }
        }
    }

    public function test_mismatched_amount_or_bonus_stops_checkout(): void
    {
        // 基本数だけ一致しても、金額や特典が異なる注文に同じ価格を割り当てない。
        foreach (['amount_jpy', 'bonus_coins'] as $field) {
            $pack = (new ShopCatalog)->packs()->get(2000);
            $pack[$field]++;
            try {
                $this->parameters($this->order($pack));
                $this->fail("{$field} の不一致を検出できませんでした。");
            } catch (HttpException $exception) {
                $this->assertSame(503, $exception->getStatusCode());
            }
        }
    }

    public function test_invalid_cutover_stops_checkout(): void
    {
        // 未設定は従来通り。値が入っていても正のUnix秒でない場合は誤った決済を防ぐ。
        $order = $this->order((new ShopCatalog)->packs()->get(2000));
        foreach (['0', '-1', 'invalid'] as $value) {
            config(['shop.stripe.sandbox_catalog_from' => $value]);
            try {
                $this->parameters($order);
                $this->fail("切替時刻 {$value} の不備を検出できませんでした。");
            } catch (HttpException $exception) {
                $this->assertSame(503, $exception->getStatusCode());
            }
        }
    }

    public static function legacyOrders(): array
    {
        return [
            '切替の1秒前' => [self::CUTOVER - 1, self::CUTOVER, 'sk_test_fixture', false, 'testing'],
            '未設定' => [self::CUTOVER, null, 'sk_test_fixture', false, 'testing'],
            '空欄' => [self::CUTOVER, '', 'sk_test_fixture', false, 'testing'],
            '本番用の鍵' => [self::CUTOVER, self::CUTOVER, 'sk_live_fixture', false, 'testing'],
            '本番用の注文' => [self::CUTOVER, self::CUTOVER, 'sk_test_fixture', true, 'testing'],
            '本番環境' => [self::CUTOVER, self::CUTOVER, 'sk_test_fixture', false, 'production'],
            '本番決済' => [self::CUTOVER, self::CUTOVER, 'sk_live_fixture', true, 'production'],
            '制限付き本番鍵の決済' => [self::CUTOVER, self::CUTOVER, 'rk_live_fixture', true, 'production'],
        ];
    }

    #[DataProvider('legacyOrders')]
    public function test_other_orders_keep_inline_prices_without_automatic_tax(
        int $createdAt, int|string|null $cutover, string $secret, bool $live, string $environment
    ): void {
        $this->app['env'] = $environment;
        config(['shop.stripe.secret' => $secret, 'shop.stripe.sandbox_catalog_from' => $cutover]);
        $order = $this->order((new ShopCatalog)->packs()->get(2000), $createdAt);
        $order->stripe_live = $live;

        $params = $this->parameters($order);
        // 本番の都度価格もEndiveで廃止された指定を送らず、カードだけを許可する。
        $this->assertArrayNotHasKey('payment_method_types', $params);
        $this->assertSame(['card'], $params['allowed_payment_method_types']);
        $line = $params['line_items'][0];
        $this->assertArrayNotHasKey('price', $line);
        $this->assertSame('jpy', $line['price_data']['currency']);
        $this->assertSame(3200, $line['price_data']['unit_amount']);
        $this->assertArrayNotHasKey('automatic_tax', $params);
    }

    private function order(array $pack, int $createdAt = self::CUTOVER): ShopOrder
    {
        // 日時形式を指定し、DB接続や注文の保存をせずに購入時の内容を再現する。
        return (new ShopOrder)->setDateFormat('Y-m-d H:i:s')->forceFill([
            'id' => 42, 'user_id' => 7, 'reference' => 'test-order', 'stripe_live' => false,
            'product_code' => $pack['code'], 'amount_jpy' => $pack['amount_jpy'],
            'base_coins' => $pack['base_coins'], 'bonus_coins' => $pack['bonus_coins'],
            'bonus_percent' => $pack['bonus_percent'],
            'created_at' => CarbonImmutable::createFromTimestamp($createdAt, config('app.timezone')),
        ]);
    }

    private function parameters(ShopOrder $order): array
    {
        // Stripeへの送信は行わず、Checkout作成直前のパラメータだけを検証する。
        return (new class extends StripeCheckout
        {
            public function sessionParameters(ShopOrder $order): array
            {
                return parent::sessionParameters($order);
            }
        })->sessionParameters($order);
    }
}

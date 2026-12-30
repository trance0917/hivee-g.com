<?php

namespace Tests\Feature;

use Mockery;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

final class RegisterStripeCoinsTest extends TestCase
{
    private ClientInterface $original;

    private string $account = 'acct_1Uod8C2X5mAYcJI5';

    private array $products = [];

    private int $writes = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // SDKのリクエストとレスポンス変換を通し、外部通信だけを偽装する。実鍵も実DBも使わない。
        $this->original = ApiRequestor::httpClient();
        $client = Mockery::mock(ClientInterface::class);
        $client->shouldReceive('request')->andReturnUsing(function ($method, $url, $headers, $params) {
            $response = match ($method.' '.parse_url($url, PHP_URL_PATH)) {
                'get /v1/account' => ['object' => 'account', 'id' => $this->account],
                'get /v1/products' => ['object' => 'list', 'url' => '/v1/products', 'has_more' => false,
                    'data' => array_values($this->products)],
                'post /v1/products' => $this->createProduct($params, $headers),
                default => $this->fail("意図しないAPI呼び出し {$method} {$url}"),
            };

            return [json_encode($response, JSON_THROW_ON_ERROR), 200, []];
        });
        ApiRequestor::setHttpClient($client);
        config(['shop.stripe.secret' => 'sk_live_fixture']);
        $this->app['env'] = 'production';
    }

    protected function tearDown(): void
    {
        // SDKの共有クライアントを他のテストに持ち越さない。
        ApiRequestor::setHttpClient($this->original);
        $this->app['env'] = 'testing';
        parent::tearDown();
    }

    private function createProduct(array $params, array $headers): array
    {
        $this->writes++;
        $id = $params['id'];
        $this->assertArrayNotHasKey($id, $this->products);
        $this->assertContains('Idempotency-Key: register-'.$id, $headers);
        $this->assertSame(['default_price'], $params['expand']);
        $this->assertSame('txcd_10000000', $params['tax_code']);
        $price = $params['default_price_data'];
        $this->assertSame('jpy', $price['currency']);
        $this->assertSame('inclusive', $price['tax_behavior']);
        $this->assertArrayNotHasKey('recurring', $price);
        unset($params['default_price_data'], $params['expand']);

        return $this->products[$id] = $params + [
            'object' => 'product', 'livemode' => true, 'active' => true,
            'default_price' => $price + [
                'object' => 'price', 'id' => 'price_'.$this->writes, 'product' => $id,
                'livemode' => true, 'active' => true, 'type' => 'one_time',
            ],
        ];
    }

    public function test_preview_and_declining_confirmation_never_write(): void
    {
        $this->artisan('shop:stripe-coins')->expectsOutputToContain('新規登録予定 10 件')->assertSuccessful();
        $this->artisan('shop:stripe-coins --apply')
            ->expectsConfirmation('本番に 10 件の商品と価格を登録しますか？', 'no')->assertFailed();
        $this->assertSame(0, $this->writes);
    }

    public function test_registers_all_packs_once_and_resumes_from_partial_catalog(): void
    {
        $this->artisan('shop:stripe-coins --apply')
            ->expectsConfirmation('本番に 10 件の商品と価格を登録しますか？', 'yes')->assertSuccessful();
        $this->assertSame(10, $this->writes);
        $this->assertSame('Hivee 39,062 コイン（税込）', $this->products['hivee_coins_31250_50000_7812']['name']);
        foreach ($this->products as $product) {
            $terms = $product['metadata']['base_coins'].':'.$product['default_price']['unit_amount'].':'.$product['metadata']['bonus_coins'];
            $this->assertArrayHasKey($terms, config('shop.stripe.sandbox_prices'));
        }

        // 途中まで登録済みなら不足分のみ、すべて揃った状態では再実行してもPOSTしない。
        unset($this->products['hivee_coins_100_160_0']);
        $this->artisan('shop:stripe-coins --apply')
            ->expectsConfirmation('本番に 1 件の商品と価格を登録しますか？', 'yes')->assertSuccessful();
        $this->artisan('shop:stripe-coins --apply')->assertSuccessful();
        $this->assertSame(11, $this->writes);
    }

    public function test_price_conflict_in_last_pack_blocks_all_writes(): void
    {
        $this->artisan('shop:stripe-coins --apply')
            ->expectsConfirmation('本番に 10 件の商品と価格を登録しますか？', 'yes')->assertSuccessful();
        unset($this->products['hivee_coins_100_160_0']);
        $this->products['hivee_coins_31250_50000_7812']['default_price']['unit_amount'] = 49999;
        $this->artisan('shop:stripe-coins --apply')->expectsOutputToContain('設定の相違')->assertFailed();
        $this->assertSame(10, $this->writes);
    }

    public function test_environment_key_and_account_must_all_match(): void
    {
        $this->app['env'] = 'local';
        $this->artisan('shop:stripe-coins --apply')->assertFailed();
        $this->app['env'] = 'production';
        config(['shop.stripe.secret' => 'sk_test_fixture']);
        $this->artisan('shop:stripe-coins --apply')->assertFailed();
        config(['shop.stripe.secret' => 'sk_live_fixture']);
        $this->account = 'acct_other';
        $this->artisan('shop:stripe-coins --apply')->assertFailed();
        $this->assertSame(0, $this->writes);
    }
}

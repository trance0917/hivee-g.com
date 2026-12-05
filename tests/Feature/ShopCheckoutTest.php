<?php

namespace Tests\Feature;

use App\Models\ShopCoinEntry;
use App\Models\User;
use App\Services\ShopCheckout;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ShopCheckoutTest extends TestCase
{
    private const URL = '/api/shop/orders';

    protected function setUp(): void
    {
        parent::setUp();
        // 通常はメモリDB。並列検証だけは専用ソケットの使い捨てMariaDBに接続する。
        if ($socket = getenv('SHOP_TEST_SOCKET')) {
            $this->assertStringStartsWith('/tmp/hivee-shop-mysql.', $socket);
            config(['database.default' => 'mysql', 'database.connections.mysql.unix_socket' => $socket,
                'database.connections.mysql.database' => 'shop_test', 'database.connections.mysql.username' => 'root',
                'database.connections.mysql.password' => '', 'database.connections.mysql.url' => null]);
        } else {
            $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        }
        config(['shop.mock_payments' => true]);
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->softDeletes();
        });
        foreach (['2026_11_30_010000', '2026_11_30_010001', '2026_11_30_010003', '2026_11_30_010005',
            '2026_11_30_010006', '2026_11_30_010007', '2026_11_30_010008', '2026_12_01_010000'] as $prefix) {
            (require glob(database_path("migrations/{$prefix}_*.php"))[0])->up();
        }
        DB::table('item_categories')->insert([['code' => 'consumable', 'name' => '消耗品'], ['code' => 'harvest', 'name' => '収穫物']]);
        (require database_path('migrations/2026_12_05_010000_register_harvest_bells.php'))->up();
        (require database_path('migrations/2026_12_05_020000_create_shop_transactions.php'))->up();
        DB::table('users')->insert([['id' => 1, 'name' => '春'], ['id' => 2, 'name' => '秋']]);
        $this->actingAs(User::findOrFail(1));
    }

    private function topup(string $code = '2000'): array
    {
        return ['reference' => (string) Str::uuid(), 'kind' => 'topup', 'code' => $code, 'quantity' => 1];
    }

    private function bell(int $qty = 1): array
    {
        return ['reference' => (string) Str::uuid(), 'kind' => 'item', 'code' => 'twin_harvest_bell', 'unit_coins' => 50, 'quantity' => $qty];
    }

    public function test_catalog_has_nine_exact_packs_three_prices_and_only_saleable_items(): void
    {
        $harvestId = DB::table('item_categories')->where('code', 'harvest')->value('id');
        DB::table('items')->insert(['code' => 'rice', 'name' => '米', 'category_id' => $harvestId]);
        config(['shop.products.rice' => ['price' => 1, 'filter' => 'other']]);
        $data = $this->getJson('/api/shop')->assertOk()->json();
        $totals = [];
        foreach ($data['packs'] as $p) {
            $totals[] = [$p['amount_jpy'], $p['base_coins'], $p['bonus_percent'], $p['base_coins'] + $p['bonus_coins']];
        }
        $this->assertSame([[160, 100, 0, 100], [480, 300, 0, 300], [800, 500, 0, 500], [1600, 1000, 0, 1000],
            [3200, 2000, 5, 2100], [4800, 3000, 7, 3210], [8000, 5000, 10, 5500], [16000, 10000, 15, 11500], [30000, 18750, 20, 22500]], $totals);
        $this->assertSame([50, 90, 130], array_column($data['products'], 'price'));
        $this->assertSame('喜びの稲鈴', $data['products'][0]['name']);
        $this->postJson(self::URL, array_replace($this->bell(), ['code' => 'rice', 'unit_coins' => 1]))->assertUnprocessable();
    }

    public function test_payment_retries_and_return_page_reads_credit_only_once(): void
    {
        $request = $this->topup();
        $this->postJson(self::URL, $request + ['amount_jpy' => 1, 'bonus_coins' => 9999])->assertOk()
            ->assertJsonPath('amount_jpy', 3200)->assertJsonPath('entry.balance_after', 2100);
        $this->postJson(self::URL, $request)->assertOk()->assertJsonPath('reference', $request['reference']);
        $url = self::URL.'/'.$request['reference'];
        $this->getJson($url)->assertOk();
        $this->getJson($url)->assertOk();
        $this->postJson(self::URL, array_replace($request, ['code' => '100']))->assertConflict();
        $this->assertDatabaseCount('shop_coin_entries', 1);
        $this->assertDatabaseCount('shop_orders', 1);
        $this->actingAs(User::findOrFail(2));
        $this->getJson($url)->assertNotFound();
        $this->getJson(self::URL.'?kind=topup')->assertJsonCount(0, 'data');
        $this->getJson('/api/shop')->assertJsonPath('balance', 0);
    }

    public function test_item_debit_delivery_and_historical_price_are_consistent(): void
    {
        $this->postJson(self::URL, $this->topup())->assertOk();
        $buy = $this->bell(2);
        $this->postJson(self::URL, $buy)->assertOk()->assertJsonPath('entry.delta', -100);
        $this->postJson(self::URL, $buy)->assertOk();
        $this->getJson('/api/shop')->assertJsonPath('balance', 2000);
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'quantity' => 2]);
        DB::table('items')->where('code', $buy['code'])->update(['name' => '後日の品名']);
        config(['shop.products.twin_harvest_bell.price' => 75]);
        $this->getJson(self::URL.'?kind=item')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_name', '喜びの稲鈴')->assertJsonPath('data.0.unit_coins', 50);
        $this->postJson(self::URL, $this->bell())->assertUnprocessable();
        $this->postJson(self::URL, array_replace($buy, ['quantity' => 3]))->assertConflict();
        $this->postJson(self::URL, array_replace($buy, ['unit_coins' => 75]))->assertConflict();
        $this->postJson(self::URL, $buy)->assertOk()->assertJsonPath('unit_coins', 50);
        $this->assertDatabaseCount('shop_coin_entries', 2);
    }

    public function test_insufficient_coins_invalid_inputs_and_full_warehouse_leave_no_partial_order(): void
    {
        $this->postJson(self::URL, $this->bell())->assertUnprocessable();
        $this->postJson(self::URL, $this->bell(0))->assertUnprocessable();
        $this->postJson(self::URL, $this->topup('missing'))->assertUnprocessable();
        $this->postJson(self::URL, array_replace($this->topup(), ['quantity' => 2]))->assertUnprocessable();
        $this->assertDatabaseCount('shop_orders', 0);
        $this->postJson(self::URL, $this->topup('100'))->assertOk();
        $this->postJson(self::URL, array_replace($this->bell(), ['unit_coins' => 1]))->assertUnprocessable();
        DB::table('user_items')->insert(['user_id' => 1, 'item_id' => DB::table('items')->value('id'), 'quantity' => 199]);
        $this->postJson(self::URL, $this->bell(2))->assertUnprocessable();
        $this->postJson(self::URL, $this->bell())->assertOk()->assertJsonPath('entry.balance_after', 50);
        $this->assertDatabaseCount('shop_coin_entries', 2);
        $this->assertEquals(200, DB::table('user_items')->sum('quantity'));
        DB::table('user_inventory_expansions')->insert(['user_id' => 1, 'added_quantity' => 1,
            'source_type' => 'item', 'grant_key' => 'test-expand', 'granted_at' => now()]);
        $this->postJson(self::URL, $this->bell())->assertOk()->assertJsonPath('entry.balance_after', 0);
        $this->assertEquals(201, DB::table('user_items')->sum('quantity'));
    }

    public function test_failure_during_booking_rolls_back_delivery_and_order(): void
    {
        $this->postJson(self::URL, $this->topup())->assertOk();
        ShopCoinEntry::creating(static function () {
            throw new \RuntimeException('test write failure');
        });
        $this->postJson(self::URL, $this->bell())->assertServerError();
        $this->assertDatabaseCount('shop_orders', 1);
        $this->assertDatabaseCount('shop_coin_entries', 1);
        $this->assertDatabaseCount('user_items', 0);
    }

    public function test_disabled_mock_cannot_credit_and_guest_cannot_read_or_pay(): void
    {
        config(['shop.mock_payments' => false]);
        $this->postJson(self::URL, $this->topup())->assertStatus(503);
        auth()->guard('web')->logout();
        auth()->forgetGuards();
        $this->getJson('/api/shop')->assertUnauthorized();
        $this->postJson(self::URL, $this->topup())->assertUnauthorized();
        $this->assertDatabaseCount('shop_orders', 0);
    }

    public function test_concurrent_retries_and_competing_purchases_use_real_database_locks(): void
    {
        if (! getenv('SHOP_TEST_SOCKET')) {
            $this->markTestSkipped('専用MariaDBソケットを指定して並列実行するテスト');
        }
        $this->race([$payment = $this->topup('100'), $payment], 2);
        $this->assertDatabaseCount('shop_coin_entries', 1);
        // 100コインで100コインの商品購入を2件同時に指示しても、成立できるのは1件。
        $this->race([$this->bell(2), $this->bell(2)], 1);
        $this->assertDatabaseCount('shop_coin_entries', 2);
        $this->assertEquals(2, DB::table('user_items')->sum('quantity'));
        $this->assertSame(0, app(ShopCheckout::class)->balance(1));
    }

    private function race(array $intents, int $successes): void
    {
        DB::disconnect();
        $children = [];
        foreach ($intents as $intent) {
            [$reader,$writer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $pid = pcntl_fork();
            if ($pid === 0) {
                fclose($writer);
                fread($reader, 1);
                try {
                    app(ShopCheckout::class)->purchase(1, $intent);
                    exit(0);
                } catch (ValidationException) {
                    exit(1);
                } catch (\Throwable $exception) {
                    fwrite(STDERR, $exception->getMessage());
                    exit(2);
                }
            }
            $this->assertGreaterThan(0, $pid);
            fclose($reader);
            $children[] = [$pid, $writer];
        }
        foreach ($children as [,$writer]) {
            fwrite($writer, '1');
            fclose($writer);
        }
        $completed = 0;
        foreach ($children as [$pid]) {
            pcntl_waitpid($pid, $status);
            $this->assertTrue(pcntl_wifexited($status));
            $code = pcntl_wexitstatus($status);
            $this->assertContains($code,[0, 1]);
            $completed += ($code === 0 ? 1 : 0);
        }
        $this->assertSame($successes,$completed);
    }
}

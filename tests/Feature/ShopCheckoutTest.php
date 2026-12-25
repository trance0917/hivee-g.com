<?php

namespace Tests\Feature;

use App\Models\ShopCoinEntry;
use App\Models\User;
use App\Services\Bosses\Catalog as BossCatalog;
use App\Services\Bosses\Dispatch;
use App\Services\ShopCheckout;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ShopCheckoutTest extends TestCase
{
    private const URL = '/api/shop/orders';

    public function test_sandbox_rejects_missing_price_before_creating_a_pending_order(): void
    {
        // カタログ更新漏れで利用者の購入履歴に再開できない注文を残さない。
        config([
            'shop.stripe.enabled' => true, 'shop.stripe.secret' => 'sk_test_fixture',
            'shop.stripe.webhook' => 'whsec_fixture', 'shop.stripe.sandbox_catalog_from' => '1',
            'shop.stripe.sandbox_prices' => [],
        ]);
        $this->mock(\App\Services\StripeCheckout::class)->shouldNotReceive('start');
        $this->postJson(self::URL, $this->topup('2000') + ['amount_jpy' => 3200, 'bonus_coins' => 100])
            ->assertStatus(503);
        $this->assertDatabaseCount('shop_orders', 0);
        $this->assertDatabaseCount('shop_coin_entries', 0);
    }

    #[TestWith(['sk_test_fixture', false])]
    #[TestWith(['rk_live_fixture', true])]
    public function test_stripe_requires_a_signed_matching_payment_and_replay_is_safe(string $key, bool $live): void
    {
        // 外部決済を発生させず、SDKの署名照合から台帳記録までを通す。
        config(['shop.stripe.enabled'=>true, 'shop.stripe.secret'=>$key, 'shop.stripe.webhook'=>'whsec_fixture',
            'shop.stripe.sandbox_catalog_from' => '1']);
        $stripe = new class extends \App\Services\StripeCheckout {
            public array $fixture;
            public bool $sessionLive;

            protected function session(\App\Models\ShopOrder $order): array
            {
                return $this->fixture = [
                    'id'=>'cs_test_fixture', 'object'=>'checkout.session', 'metadata'=>['hivee_order'=>(string)$order->id, 'hivee_user'=>'1'],
                    'livemode'=>$this->sessionLive, 'mode'=>'payment', 'currency'=>'jpy', 'client_reference_id'=>$order->reference,
                    'amount_total'=>$order->amount_jpy, 'status'=>'open', 'payment_status'=>'unpaid', 'url'=>'https://checkout.stripe.com/test',
                ];
            }
        };
        // API側のモードは注文の値から独立させ、制限付き本番鍵の注文がテスト扱いになる回帰を検出する。
        $stripe->sessionLive = $live;
        $this->app->instance(\App\Services\StripeCheckout::class, $stripe);
        $this->postJson(self::URL, $this->topup('100') + ['amount_jpy'=>160,'bonus_coins'=>0])->assertOk()->assertJsonPath('status','pending');
        $this->assertDatabaseHas('shop_orders', ['stripe_live' => $live]);
        $send = function ($session, $secret = 'whsec_fixture') {
            $time = time();
            $raw = json_encode(['id'=>'evt_fixture','type'=>'checkout.session.completed','object'=>'event','data'=>['object'=>$session]]);
            $signature = hash_hmac('sha256', $time.'.'.$raw, $secret);
            return $this->call('POST', '/api/stripe/webhook', [], [], [], [
                'CONTENT_TYPE'=>'application/json','HTTP_STRIPE_SIGNATURE'=>'t='.$time.',v1='.$signature,
            ], $raw);
        };
        $paid = array_replace($stripe->fixture, ['status'=>'complete','payment_status'=>'paid','payment_intent'=>'pi_fixture']);
        $send($paid, 'invalid')->assertStatus(400);
        $send(array_replace($paid, ['livemode' => ! $live]))->assertConflict();
        $send(array_replace($paid, ['amount_total'=>1]))->assertConflict();
        $send($stripe->fixture)->assertNoContent();
        $this->assertDatabaseCount('shop_coin_entries', 0);
        $send($paid)->assertNoContent();
        $send($paid)->assertNoContent();
        $this->assertDatabaseCount('shop_coin_entries', 1);
        $this->assertDatabaseHas('shop_coin_lots', ['remaining'=>100]);
    }

    public function test_stripe_return_verifies_only_the_owners_saved_session_before_a_late_webhook(): void
    {
        // Stripeの戻りと通知の順序が入れ替わっても、同じ明細を返し、新しいセッションを作らない。
        config(['shop.stripe.enabled' => true, 'shop.stripe.secret' => 'sk_test_fixture',
            'shop.stripe.webhook' => 'whsec_fixture', 'shop.stripe.sandbox_catalog_from' => '1']);
        $stripe = new class extends \App\Services\StripeCheckout {
            public array $fixture;
            public array $sessions = [];

            protected function session(\App\Models\ShopOrder $order): array
            {
                $this->sessions[] = $order->provider_reference;

                return $this->fixture ??= [
                    'id' => 'cs_test_return', 'object' => 'checkout.session', 'livemode' => false,
                    'metadata' => ['hivee_order' => (string) $order->id, 'hivee_user' => (string) $order->user_id],
                    'mode' => 'payment', 'currency' => 'jpy', 'client_reference_id' => $order->reference,
                    'amount_total' => 50000, 'status' => 'open', 'payment_status' => 'unpaid',
                    'url' => 'https://checkout.stripe.com/test',
                ];
            }
        };
        $this->app->instance(\App\Services\StripeCheckout::class, $stripe);
        $intent = $this->topup('31250') + ['amount_jpy' => 50000, 'bonus_coins' => 7812];
        $url = self::URL.'/'.$intent['reference'];
        $this->postJson(self::URL, $intent)->assertOk()->assertJsonPath('status', 'pending');
        $this->actingAs(User::findOrFail(2))->postJson($url.'/verify')->assertNotFound();
        $this->actingAs(User::findOrFail(1))->getJson($url)->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame([null], $stripe->sessions);
        $this->postJson($url.'/verify')->assertOk()->assertJsonPath('can_resume', true)
            ->assertJsonMissingPath('checkout_url')->assertJsonMissingPath('provider_reference');

        // ブラウザで戻って同じプランを選ぶと、保存済みのセッションを再取得して決済画面に戻る。
        $this->postJson(self::URL, $intent)->assertOk()->assertJsonPath('checkout_url', $stripe->fixture['url'])
            ->assertJsonPath('reference', $intent['reference']);
        $this->assertSame([null, 'cs_test_return', 'cs_test_return'], $stripe->sessions);
        $this->assertDatabaseCount('shop_orders', 1);
        $this->assertDatabaseCount('shop_coin_entries', 0);

        // 入金待ちの段階では再開も付与も行わず、金額が異なる応答は拒否する。
        $stripe->fixture['status'] = 'complete';
        $this->postJson($url.'/verify')->assertOk()->assertJsonPath('status', 'pending')->assertJsonMissingPath('can_resume');
        $stripe->fixture['payment_status'] = 'paid';
        $stripe->fixture['payment_intent'] = 'pi_test_return';
        $stripe->fixture['amount_total'] = 1;
        $this->postJson($url.'/verify')->assertConflict();
        $this->assertDatabaseCount('shop_coin_entries', 0);
        $stripe->fixture['amount_total'] = 50000;
        $this->postJson($url.'/verify')->assertOk()->assertJsonPath('status', 'completed')
            ->assertJsonPath('entry.delta', 39062)->assertJsonMissingPath('can_resume');
        $stripe->reconcile($stripe->fixture);
        $this->postJson($url.'/verify')->assertOk()->assertJsonPath('entry.balance_after', 39062);
        // 完了後に古い購入ボタンから再送されても、支払い画面を再発行しない。
        $this->postJson(self::URL, $intent)->assertOk()->assertJsonPath('status', 'completed')->assertJsonMissingPath('checkout_url');
        $this->assertSame([null, ...array_fill(0, 5, 'cs_test_return')], $stripe->sessions);
        $this->assertDatabaseCount('shop_coin_entries', 1);
        $this->assertDatabaseCount('shop_coin_lots', 1);
    }

    public function test_pre_migration_paid_balance_and_free_credit_survive_expiry(): void
    {
        // 導入前の有料100と無償50を再現。通常商品は無償を先に使い、新規購入分だけが失効する。
        $this->postJson(self::URL, $this->topup('100'))->assertOk();
        DB::table('shop_coin_lots')->delete();
        DB::table('shop_coin_entries')->update(['balance_after'=>150]);
        $this->postJson(self::URL,$this->topup('2000'))->assertOk();
        $this->postJson(self::URL,$this->bell(1))->assertOk();
        $this->assertDatabaseCount('shop_coin_allocations',0);
        $this->assertDatabaseHas('shop_coin_lots',['remaining'=>2100]);
        $this->travel(367)->days();
        $this->getJson('/api/shop')->assertOk()->assertJsonPath('balance',100)->assertJsonPath('legacy_paid',100);
        $this->assertDatabaseHas('shop_coin_entries',['delta'=>-2100,'paid_balance_after'=>100]);
    }

    public function test_expiry_uses_japan_anniversary_and_spends_earliest_lot_first(): void
    {
        // うるう日の付与は翌年2月末の同時刻まで。定期処理と画面更新が競合しても失効は一度だけ。
        $this->travelTo(now()->parse('2028-02-29 12:10:00'));
        $this->postJson(self::URL, $this->topup('100'))->assertOk();
        $this->travel(1)->day();
        $this->postJson(self::URL, $this->topup('100'))->assertOk();
        $this->postJson(self::URL, $this->bell(1))->assertOk();
        $this->assertDatabaseHas('shop_coin_lots', ['expires_at'=>'2029-02-28 12:10:00', 'remaining'=>50]);
        $this->travelTo(now()->parse('2029-02-28 12:09:59'));
        $this->getJson('/api/shop')->assertOk()->assertJsonPath('balance',150);
        $this->travel(1)->second();
        \App\Services\ShopWallet::expireDue();
        $this->getJson('/api/shop')->assertOk()->assertJsonPath('balance',100);
        $this->assertSame(1, DB::table('shop_orders')->where('kind','expiry')->count());
    }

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
        // ローカルのStripe接続設定を引き継がず、決済を検証するテストだけ明示的に有効化する。
        config(['shop.mock_payments' => true, 'shop.stripe.enabled' => false, 'shop.stripe.sandbox_catalog_from' => null]);
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            // 管理者の取引照会では公開IDも表示する。
            $t->string('text_id')->nullable();
            $t->unsignedBigInteger('village_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('characters', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained();
            $t->unsignedBigInteger('village_id');
            $t->unsignedTinyInteger('slot');
            $t->unsignedTinyInteger('specialty')->nullable();
            $t->string('name')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'slot']);
        });
        foreach (['2026_09_09_233543', '2026_11_30_010000', '2026_11_30_010001', '2026_11_30_010002', '2026_11_30_010003', '2026_11_30_010005',
            '2026_11_30_010006', '2026_11_30_010007', '2026_11_30_010008', '2026_11_30_010009', '2026_12_01_010000', '2026_12_05_060000'] as $prefix) {
            (require glob(database_path("migrations/{$prefix}_*.php"))[0])->up();
        }
        DB::table('item_categories')->insert([['code' => 'consumable', 'name' => '消耗品'], ['code' => 'harvest', 'name' => '収穫物']]);
        (require database_path('migrations/2026_12_05_010000_register_harvest_bells.php'))->up();
        (require database_path('migrations/2026_12_05_020000_create_shop_transactions.php'))->up();
        // 注文と同じテスト用DBで期限・充当先も追う。
        (require database_path('migrations/2026_12_20_030000_add_shop_settlement.php'))->up();
        (require database_path('migrations/2026_12_06_230000_add_shop_price_coins_to_items.php'))->up();
        (require database_path('migrations/2026_12_06_235000_initialize_shop_item_prices.php'))->up();
        (require database_path('migrations/2026_12_07_060000_create_shop_bundles.php'))->up();
        (require database_path('migrations/2026_12_07_070000_add_inventory_discards.php'))->up();
        (require database_path('migrations/2026_12_07_090000_create_shop_gachas.php'))->up();
        (require database_path('migrations/2026_12_08_010000_create_user_harvest_collection.php'))->up();
        DB::table('users')->insert([['id' => 1, 'name' => '春'], ['id' => 2, 'name' => '秋']]);
        $this->actingAs(User::findOrFail(1));
    }

    private function topup(string $code = '2000'): array
    {
        return ['reference' => (string) Str::uuid(), 'kind' => 'topup', 'code' => $code, 'quantity' => 1];
    }

    private function starterBundles(): array
    {
        $category = DB::table('item_categories')->where('code', 'consumable')->value('id');
        foreach (['leafdew_nectar' => 30, 'moonlight_nectar' => 50, 'starcrown_nectar' => 80, 'warehouse_expansion_ticket' => 100] as $code => $price) {
            DB::table('items')->insert(['category_id' => $category, 'code' => $code, 'name' => $code, 'shop_price_coins' => $price]);
        }
        (require database_path('migrations/2026_12_07_060001_register_starter_bundles.php'))->up();
        return $this->getJson('/api/shop')->assertOk()->json('bundles');
    }

    private function gachaSettings(int $price = 100): array
    {
        $bell = DB::table('items')->where('code', 'twin_harvest_bell')->value('id');
        return ['name' => '鈴ガチャ', 'price' => $price, 'is_active' => 1, 'position' => 1,
            'prizes' => [['item_id' => $bell, 'percent' => '100.00', 'position' => 1]]];
    }

    private function drawIntent(array $offer, int $count): array
    {
        return ['reference' => (string) Str::uuid(), 'kind' => 'gacha', 'code' => $offer['code'],
            'quantity' => $count, 'unit_coins' => $offer['price'], 'quote' => $offer['quote']];
    }

    public function test_gacha_admin_drafts_probability_display_order_and_sale_window(): void
    {
        $url = '/settings/shop-gachas';
        config(['settings.username' => 'admin', 'settings.password' => 'test']);
        $this->get($url)->assertUnauthorized();
        $this->withBasicAuth('admin', 'test')->withoutVite();
        $this->get($url)->assertOk()->assertSee('狩猟用装備ガチャ')->assertSee('防具ガチャ');
        $this->get($url.'/create')->assertOk()->assertSee('抽選内訳');
        $this->assertDatabaseCount('shop_gachas', 5);
        $this->getJson('/api/shop')->assertOk()->assertJsonCount(0, 'gachas');
        $data = $this->gachaSettings();
        $this->post($url, $data)->assertRedirect($url);
        $data['name'] = '期間限定';
        $data['starts_on'] = $data['ends_on'] = '2026-12-09';
        $data['position'] = 0;
        $data['prizes'][0]['percent'] = '99.99';
        $this->putJson($url.'/1', $data)->assertUnprocessable()->assertJsonValidationErrors('prizes');
        $rare = DB::table('items')->where('code', 'golden_harvest_bells')->value('id');
        $data['prizes'][] = ['item_id' => $rare, 'percent' => '0.01', 'position' => 0];
        $this->put($url.'/1', $data)->assertRedirect($url);
        $this->get($url.'/1')->assertOk()->assertSee('期間限定');
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-08T14:59:59Z'));
        $this->getJson('/api/shop')->assertJsonCount(1, 'gachas')->assertJsonPath('gachas.0.days_left', null);
        $this->travel(1)->second();
        $offer = $this->getJson('/api/shop')->assertJsonCount(2, 'gachas')->assertJsonPath('gachas.0.name', '期間限定')
            ->assertJsonPath('gachas.0.days_left', 1)->assertJsonPath('gachas.0.prizes.0.chance_bp', 1)->json('gachas.0');
        $draw = app(\App\Services\ShopGachas::class);
        $this->assertSame($rare, $draw->prizeAt($offer['prizes'], 1));
        foreach ([2, 10000] as $ticket) {
            $this->assertSame($data['prizes'][0]['item_id'], $draw->prizeAt($offer['prizes'], $ticket));
        }
        $intent = $this->drawIntent($offer, 1);
        $data['prizes'][0]['percent'] = '99.98';
        $data['prizes'][1]['percent'] = '0.02';
        $this->put($url.'/1', $data)->assertRedirect();
        $this->postJson(self::URL, $intent)->assertUnprocessable()->assertJsonValidationErrors('code');
        $intent = $this->drawIntent($this->getJson('/api/shop')->json('gachas.0'), 1);
        $this->travel(1)->day();
        $this->postJson(self::URL, $intent)->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertDatabaseCount('shop_orders', 0);
    }

    public function test_paid_gacha_charges_once_for_ten_independent_equipment_draws_and_keeps_receipt(): void
    {
        $category = DB::table('item_categories')->insertGetId(['code' => 'equipment', 'name' => '装備品']);
        $item = DB::table('items')->insertGetId(['category_id' => $category, 'code' => 'test_hat', 'name' => '森の帽子']);
        $data = $this->gachaSettings(210);
        $data['prizes'][0]['item_id'] = $item;
        config(['settings.username' => 'admin', 'settings.password' => 'test']);
        $this->withBasicAuth('admin', 'test')->put('/settings/shop-gachas/1', $data)->assertRedirect();
        $this->postJson(self::URL, $this->topup())->assertOk();
        $offer = $this->getJson('/api/shop')->assertJsonPath('paid_balance', 2100)->json('gachas.0');
        $ten = $this->drawIntent($offer, 10);
        $one = $this->drawIntent($offer, 1);
        foreach ([0, 2, 9, 11] as $invalid) {
            $this->postJson(self::URL, array_replace($ten, ['quantity' => $invalid]))->assertUnprocessable();
        }
        $receipt = $this->postJson(self::URL, $ten)->assertOk()->assertJsonPath('entry.delta', -1890)
            ->assertJsonPath('gacha_details.wins', array_fill(0, 10, $item))->json();
        $this->postJson(self::URL, $ten)->assertOk()->assertJsonPath('gacha_details', $receipt['gacha_details']);
        $this->postJson(self::URL, array_replace($ten, ['quantity' => 1]))->assertConflict();
        $this->postJson(self::URL, $one)->assertOk()->assertJsonPath('entry.balance_after', 0);
        $this->postJson(self::URL, $this->drawIntent($offer, 1))->assertUnprocessable()->assertJsonValidationErrors('balance');
        $this->assertDatabaseCount('equipment_instances', 11);
        DB::table('shop_gachas')->where('id', 1)->update(['is_active' => false]);
        $this->postJson(self::URL, $ten)->assertOk()->assertJsonPath('gacha_details', $receipt['gacha_details']);
        $this->getJson(self::URL.'?kind=item')->assertJsonCount(2, 'data');
        $this->actingAs(User::findOrFail(2))->getJson(self::URL.'/'.$ten['reference'])->assertNotFound();
    }

    public function test_gacha_rejects_unpaid_balance_and_rolls_back_failed_ledger_write(): void
    {
        $data = $this->gachaSettings();
        config(['settings.username' => 'admin', 'settings.password' => 'test']);
        $this->withBasicAuth('admin', 'test')->put('/settings/shop-gachas/1', $data)->assertRedirect();
        $this->postJson(self::URL, $this->topup('100'))->assertOk();
        $offer = $this->getJson('/api/shop')->json('gachas.0');
        $intent = $this->drawIntent($offer, 1);
        DB::table('shop_coin_entries')->update(['paid_balance_after' => 0]);
        // テスト用の無償分には購入期限を持たせない。
        DB::table('shop_coin_lots')->delete();
        $this->postJson(self::URL, $intent)->assertUnprocessable()->assertJsonValidationErrors('balance');
        $this->postJson(self::URL, $this->topup('100'))->assertOk();
        ShopCoinEntry::creating(static fn () => throw new \RuntimeException('test write failure'));
        $this->postJson(self::URL, $intent)->assertServerError();
        $this->assertDatabaseCount('user_items', 0);
        $this->assertDatabaseMissing('shop_orders', ['kind' => 'gacha']);
        $this->assertSame(['balance' => 200, 'paid_balance' => 100], app(ShopCheckout::class)->balances(1));
    }

    private function bundleIntent(array $offer): array
    {
        return ['reference' => (string) Str::uuid(), 'kind' => 'bundle', 'code' => $offer['code'],
            'quantity' => 1, 'unit_coins' => $offer['price'], 'quote' => $offer['quote']];
    }

    public function test_starter_bundles_deliver_all_items_once_and_keep_the_original_receipt(): void
    {
        $offers = $this->starterBundles();
        $this->assertSame([300, 400, 700], array_column($offers, 'price'));
        $expected = [[3,1,1,3,1,1,1], [3,2,1,3,2,1,2], [5,3,2,5,3,2,5]];
        foreach ($offers as $i => $offer) {
            $this->assertSame($expected[$i], array_column($offer['contents'], 'quantity'));
            $this->assertSame(1, $offer['remaining']);
            $this->assertNull($offer['ends_on']);
        }
        $offer = $offers[0];
        $this->assertSame('単品購入より390コインお得', $offer['note']);
        $intent = $this->bundleIntent($offer);
        $this->postJson(self::URL, $intent)->assertUnprocessable()->assertJsonValidationErrors('balance');
        $this->postJson(self::URL, $this->topup())->assertOk();
        $this->postJson(self::URL, $intent)->assertOk()->assertJsonPath('entry.delta', -300);
        $this->postJson(self::URL, $intent)->assertOk();
        $this->postJson(self::URL, $this->bundleIntent($offer))->assertUnprocessable()->assertJsonValidationErrors('quantity');
        foreach ($offer['contents'] as $item) {
            $this->assertDatabaseHas('user_items', ['user_id' => 1, 'item_id' => $item['id'], 'quantity' => $item['quantity']]);
        }
        $this->getJson('/api/shop')->assertJsonPath('bundles.0.remaining', 0)->assertJsonPath('bundles.1.remaining', 1);
        DB::table('shop_bundles')->where('code', $offer['code'])->update(['name' => '変更後', 'price' => 900]);
        $this->getJson(self::URL.'/'.$intent['reference'])->assertJsonPath('product_name', '初心者パック')
            ->assertJsonPath('unit_coins', 300)->assertJsonPath('bundle_details.contents', $offer['contents']);
        $this->getJson(self::URL.'?kind=item')->assertJsonCount(1, 'data')->assertJsonPath('data.0.kind', 'bundle');
        // 商品マスターの変更後にも取引時点の単価と消費前後の残高を照会できる。
        config(['settings.username' => 'admin', 'settings.password' => 'test']);
        $this->withBasicAuth('admin', 'test')->withoutVite()->get('/settings/ledger?q='.$intent['reference'])
            ->assertOk()->assertSee('初心者パック')->assertSee('単価 300 コイン')
            ->assertSee('残高 2,100 → 1,800')->assertDontSee('単価 900 コイン');
        $this->actingAs(User::findOrFail(2))->getJson('/api/shop')->assertJsonPath('bundles.0.remaining', 1);
    }

    public function test_bundle_period_quota_capacity_and_changed_contents_are_checked_on_purchase(): void
    {
        $this->starterBundles();
        $id = DB::table('shop_bundles')->where('code', 'starter_pack')->value('id');
        DB::table('shop_bundles')->where('id', $id)->update(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-07', 'purchase_limit' => 3]);
        $at = fn ($time) => $this->travelTo(\Carbon\CarbonImmutable::parse($time, 'Asia/Tokyo')->setTimezone(config('app.timezone')));
        $at('2026-11-30 23:59:59');
        $this->getJson('/api/shop')->assertJsonMissing(['code' => 'starter_pack']);
        $at('2026-12-01 00:00:00');
        $offer = $this->getJson('/api/shop')->assertJsonPath('bundles.0.days_left', 7)->json('bundles.0');
        $this->postJson(self::URL, $this->topup())->assertOk();
        $bell = $offer['contents'][0]['id'];
        DB::table('shop_bundle_items')->where(['bundle_id' => $id, 'item_id' => $bell])->update(['quantity' => 2]);
        $this->postJson(self::URL, $this->bundleIntent($offer))->assertUnprocessable()->assertJsonValidationErrors('code');
        $offer = $this->getJson('/api/shop')->json('bundles.0');
        DB::table('user_items')->insert(['user_id' => 1, 'item_id' => $bell, 'quantity' => 199]);
        $this->postJson(self::URL, $this->bundleIntent($offer))->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->assertDatabaseCount('shop_orders', 1);
        $this->assertDatabaseCount('user_items', 1);
        DB::table('user_items')->where('user_id', 1)->delete();
        $at('2026-12-07 23:59:59');
        for ($i = 0; $i < 3; ++$i) {
            $this->postJson(self::URL, $this->bundleIntent($offer))->assertOk();
        }
        $this->getJson('/api/shop')->assertJsonPath('bundles.0.days_left', 1)->assertJsonPath('bundles.0.remaining', 0);
        $this->postJson(self::URL, $this->bundleIntent($offer))->assertUnprocessable();
        $this->actingAs(User::findOrFail(2))->getJson('/api/shop')->assertJsonPath('bundles.0.remaining', 3);
        $at('2026-12-08 00:00:00');
        $this->postJson(self::URL, $this->bundleIntent($offer))->assertUnprocessable()->assertJsonValidationErrors('code');
        DB::table('shop_bundles')->where('id', $id)->update(['starts_on' => '2026-12-08', 'ends_on' => '2026-12-10']);
        $this->actingAs(User::findOrFail(1))->getJson('/api/shop')->assertJsonPath('bundles.0.remaining', 3);
    }

    public function test_admin_can_create_and_edit_named_bundles_and_disable_sales(): void
    {
        config(['settings.username' => 'admin', 'settings.password' => 'test']);
        $url = '/settings/shop-bundles';
        $this->get($url)->assertUnauthorized();
        $this->withBasicAuth('admin', 'test')->withoutVite();
        $this->get($url.'/create')->assertOk()->assertSee('販売開始日');
        $bell = DB::table('items')->where('code', 'twin_harvest_bell')->value('id');
        $data = ['code' => 'trial', 'name' => '遠征セット', 'price' => 80, 'note' => '遠征用',
            'purchase_limit' => 3, 'is_active' => true, 'items' => [['item_id' => $bell, 'quantity' => 2]]];
        $this->post($url, $data)->assertRedirect($url);
        $id = DB::table('shop_bundles')->where('code', 'trial')->value('id');
        $this->get($url.'/'.$id)->assertOk()->assertSee('遠征セット');
        $this->getJson('/api/shop')->assertJsonPath('bundles.0.note', '遠征用');
        $this->putJson($url.'/'.$id, $data + ['starts_on' => '2026-12-07', 'ends_on' => '2026-12-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('ends_on');
        $this->put($url.'/'.$id, array_replace($data, ['is_active' => false]))->assertRedirect($url);
        $this->getJson('/api/shop')->assertJsonCount(0, 'bundles');
    }

    private function bell(int $qty = 1): array
    {
        return ['reference' => (string) Str::uuid(), 'kind' => 'item', 'code' => 'twin_harvest_bell', 'unit_coins' => 50, 'quantity' => $qty];
    }

    private function fairy(int $slot, int $price): array
    {
        return ['reference' => (string) Str::uuid(), 'kind' => 'fairy', 'code' => "fairy-slot-{$slot}", 'unit_coins' => $price, 'quantity' => 1];
    }

    public function test_boss_supplies_have_single_and_bulk_prices_and_arrive_in_dispatch_inventory(): void
    {
        // 討伐側は遠征で予約された在庫を除く。購入先の倉庫と派遣画面の在庫を通して確認する。
        Schema::table('user_items', fn (Blueprint $t) => $t->unsignedInteger('reserved_quantity')->default(0));
        DB::table('item_categories')->insert(['code' => 'other', 'name' => 'その他']);
        $categories = DB::table('item_categories')->pluck('id', 'code');
        foreach (BossCatalog::goods() as $code => [$name, $category, $rarity, $description]) {
            DB::table('items')->insert(compact('code', 'name', 'rarity', 'description') + ['category_id' => $categories[$category]]);
        }
        $migration = require database_path('migrations/2026_12_22_060000_initialize_boss_supply_prices.php');
        $migration->up();
        // 素材に単価があっても、販売候補にないものは一覧・購入から除外する。
        DB::table('items')->where('code', 'boss_tomori_0')->update(['shop_price_coins' => 10]);
        $products = collect($this->getJson('/api/shop')->assertOk()->json('products'))->keyBy('code');
        $this->assertFalse($products->has('boss_tomori_0'));
        $this->assertCount(16, $products->where('filter', 'boss'));
        foreach (BossCatalog::supplies() as $code => $supply) {
            $price = ($supply['kind'] === 'heal' ? [10, 15, 30, 50] : [30, 50, 80])[$supply['tier']];
            $product = $products[$code];
            $this->assertSame('consumable', $product['category']);
            $this->assertSame('boss', $product['filter']);
            $this->assertSame($supply['label'], $product['boss_effect']);
            $this->assertSame($price, $product['price']);
            $this->assertSame(['size' => 10, 'regular_price' => 10 * $price, 'price' => 9 * $price], $product['bulk_offer']);
            $this->assertFileExists(public_path($product['image']));
        }

        $this->postJson(self::URL, $this->topup())->assertOk();
        $single = ['reference' => (string) Str::uuid(), 'kind' => 'item', 'code' => 'boss_heal_30', 'unit_coins' => 10, 'quantity' => 1];
        $this->postJson(self::URL, array_replace($single, ['code' => 'boss_tomori_0']))->assertUnprocessable();
        $this->postJson(self::URL, $single)->assertOk()->assertJsonPath('entry.delta', -10);
        $bulk = ['reference' => (string) Str::uuid(), 'kind' => 'bulk', 'code' => 'boss_wing_2', 'unit_coins' => 50, 'quantity' => 10];
        $this->postJson(self::URL, $bulk)->assertOk()->assertJsonPath('entry.delta', -450);
        $this->postJson(self::URL, $bulk)->assertOk()->assertJsonPath('entry.balance_after', 1640);
        $stock = collect(app(Dispatch::class)->inventory(1))->keyBy('code');
        $this->assertSame(1, $stock['boss_heal_30']['count']);
        $this->assertSame(10, $stock['boss_wing_2']['count']);

        // 価格の再初期化でも管理者の改定を維持し、古い見積もりでは再購入させない。
        DB::table('items')->where('code', 'boss_wing_2')->update(['shop_price_coins' => 55]);
        $migration->up();
        $this->getJson('/api/shop')->assertOk()->assertJsonFragment(['code' => 'boss_wing_2', 'price' => 55]);
        $this->postJson(self::URL, array_replace($bulk, ['reference' => (string) Str::uuid()]))->assertUnprocessable();
    }

    public function test_bulk_offers_follow_single_prices_and_deliver_ten_items_per_pack(): void
    {
        $this->starterBundles(); // 花蜜と鍵も登録して単品・10個販売・セット品を同じカタログで確認する。
        $products = collect($this->getJson('/api/shop')->assertOk()->json('products'))->keyBy('code');
        $expected = ['leafdew_nectar' => 30, 'moonlight_nectar' => 50, 'starcrown_nectar' => 80,
            'twin_harvest_bell' => 50, 'golden_harvest_bells' => 90, 'midnight_harvest_bells' => 130];
        foreach ($expected as $code => $unit) {
            $this->assertSame(['size' => 10, 'regular_price' => 10 * $unit, 'price' => 9 * $unit], $products[$code]['bulk_offer']);
        }
        $this->assertNull($products['warehouse_expansion_ticket']['bulk_offer']);
        $this->postJson(self::URL, $this->topup())->assertOk();
        $intent = ['kind' => 'bulk', 'reference' => (string) Str::uuid(), 'code' => 'leafdew_nectar', 'unit_coins' => 30, 'quantity' => 20];
        $this->postJson(self::URL, $intent)->assertOk()->assertJsonPath('quantity', 20)
            ->assertJsonPath('entry.delta', -540)->assertJsonPath('entry.balance_after', 1560);
        $itemId = $products['leafdew_nectar']['id'];
        DB::table('items')->where('id', $itemId)->update(['shop_price_coins' => 31, 'name' => '改名後の花蜜']);
        $this->postJson(self::URL, $intent)->assertOk()->assertJsonPath('entry.delta', -540);
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'item_id' => $itemId, 'quantity' => 20]);
        $this->postJson(self::URL, array_replace($intent, ['kind' => 'item']))->assertConflict();
        $this->postJson(self::URL, array_replace($intent, ['reference' => (string) Str::uuid()]))->assertUnprocessable();
        $catalog = $this->getJson('/api/shop')->assertOk()->json('products');
        $offer = collect($catalog)->firstWhere('code', 'leafdew_nectar');
        $this->assertSame(['size' => 10, 'regular_price' => 310, 'price' => 279], $offer['bulk_offer']);
        $this->assertSame(20, $offer['owned_quantity']);
        $this->getJson(self::URL.'?kind=item')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.kind', 'bulk')->assertJsonPath('data.0.product_name', $products['leafdew_nectar']['name'].'×10')
            ->assertJsonPath('data.0.unit_coins', 30)->assertJsonPath('data.0.entry.delta', -540);
    }

    public function test_bulk_checkout_rejects_invalid_quantities_ineligible_items_and_insufficient_capacity_or_coins(): void
    {
        $this->starterBundles();
        $buy = array_replace($this->bell(10), ['kind' => 'bulk']);
        $this->postJson(self::URL, $buy)->assertUnprocessable()->assertJsonValidationErrors('balance');
        $this->postJson(self::URL, $this->topup())->assertOk();
        foreach ([0, 1, 9, 11, -10, 10.5] as $quantity) {
            $this->postJson(self::URL, array_replace($buy, ['quantity' => $quantity]))->assertUnprocessable();
        }
        $this->postJson(self::URL, array_replace($buy, ['code' => 'warehouse_expansion_ticket', 'unit_coins' => 100]))->assertUnprocessable();
        $this->postJson(self::URL, array_replace($buy, ['unit_coins' => 45]))->assertUnprocessable();
        $stock = ['user_id' => 1, 'item_id' => DB::table('items')->where('code', 'twin_harvest_bell')->value('id')];
        DB::table('user_items')->insert($stock + ['quantity' => 191]);
        $this->postJson(self::URL, $buy)->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->assertDatabaseHas('user_items', $stock + ['quantity' => 191]);
        $this->assertDatabaseCount('shop_coin_entries', 1);
        DB::table('user_items')->where($stock)->update(['quantity' => 190]);
        $this->postJson(self::URL, $buy)->assertOk()->assertJsonPath('entry.delta', -450);
        $this->assertDatabaseHas('user_items', $stock + ['quantity' => 200]);
    }

    public function test_gatherer_owner_can_buy_a_hunting_weapon_once_and_view_its_effects(): void
    {
        (require database_path('migrations/2026_11_30_010010_create_equipment_effects_table.php'))->up();
        (require database_path('migrations/2026_12_05_050000_create_weapon_and_crafting_tables.php'))->up();
        $category = DB::table('item_categories')->insertGetId(['code' => 'equipment', 'name' => '装備品']);
        $id = DB::table('items')->insertGetId(['code' => 'twig_bow', 'name' => '若枝の弓', 'category_id' => $category, 'shop_price_coins' => 100]);
        Schema::create('village_special_drop_items', fn (Blueprint $t) => $t->unsignedBigInteger('item_id'));
        (require database_path('migrations/2026_12_08_010000_register_village_collectibles.php'))->up();
        DB::table('village_special_drop_items')->insert(['item_id' => $id]);
        $this->assertCount(0, \App\Services\HarvestCollection::villageItems(1));
        DB::table('weapon_types')->insert(['code' => 'bow', 'name' => '弓', 'bonus_specialty' => 1]);
        DB::table('equipment_definitions')->insert(['item_id' => $id, 'slot_code' => 'weapon', 'weapon_type_code' => 'bow']);
        DB::table('weapon_type_effects')->insert(['weapon_type_code' => 'bow', 'stat_code' => 'hunting_normal_quantity',
            'operation' => 'add', 'value' => 1]);
        $this->addStarter();
        DB::table('characters')->where('user_id', 1)->update(['specialty' => 2]);
        $this->getJson('/api/shop')->assertOk()->assertJsonPath('products.0.filter', 'weapon')
            ->assertJsonPath('products.0.weapon.specialty', 1)->assertJsonCount(1, 'products.0.weapon.bonus');
        $this->postJson(self::URL, $this->topup('100'))->assertOk();
        $buy = array_replace($this->bell(), ['code' => 'twig_bow', 'unit_coins' => 100]);
        $this->postJson(self::URL, $buy)->assertOk()->assertJsonPath('entry.balance_after', 0);
        $this->postJson(self::URL, $buy)->assertOk();
        $this->getJson('/api/shop')->assertOk()->assertJsonPath('products.0.owned_quantity', 1);
        $this->assertDatabaseHas('equipment_instances', ['user_id' => 1, 'item_id' => $id, 'carrier_id' => null, 'equipment_id' => null]);
        $entry = \App\Services\HarvestCollection::villageItems(1)->sole();
        $this->assertSame('twig_bow', $entry->code);
        $this->assertEquals(0, $entry->quantity);
        $this->assertCount(0, \App\Services\HarvestCollection::villageItems(2));
        $this->getJson(self::URL.'?kind=item')->assertJsonCount(1, 'data')->assertJsonPath('data.0.product_name', '若枝の弓');
    }

    public function test_shop_coins_do_not_take_up_warehouse_capacity_when_buying_supplies(): void
    {
        // ショップコインは残高で管理し、購入した鈴の分だけ倉庫を使う。
        $this->postJson(self::URL, $this->topup('100'))->assertOk()->assertJsonPath('entry.balance_after', 100);
        $this->assertSame(0, \App\Services\WarehouseStock::used(1));
        $this->postJson(self::URL, $this->bell(2))->assertOk()->assertJsonPath('entry.balance_after', 0);
        $this->assertSame(2, \App\Services\WarehouseStock::used(1));
    }

    private function addStarter(): void
    {
        DB::table('users')->where('id', 1)->update(['village_id' => 8]);
        DB::table('characters')->insert(['user_id' => 1, 'slot' => 1, 'village_id' => 8, 'name' => '春風', 'specialty' => 1]);
        $this->actingAs(User::findOrFail(1));
    }

    public function test_item_master_lists_all_items_and_preserves_category_and_page_size(): void
    {
        config(['settings.username' => 'admin', 'settings.password' => 'test']);
        $this->withBasicAuth('admin', 'test')->withoutVite();
        $harvest = DB::table('item_categories')->where('code', 'harvest')->value('id');
        foreach (array_chunk(range(1, 501), 100) as $chunk) {
            DB::table('items')->insert(array_map(fn ($n) => [
                'code' => 'sample_'.$n, 'name' => '収穫見本'.$n, 'category_id' => $harvest,
            ], $chunk));
        }
        DB::table('terrains')->insert([['code' => 'forest', 'name' => '森'], ['code' => 'river', 'name' => '川']]);
        $sample = DB::table('items')->where('code', 'sample_1')->value('id');
        DB::table('items')->where('id', $sample)->update(['rarity' => 'rare']);
        foreach ([['forest', 1], ['forest', 2], ['river', 2]] as [$code, $specialty]) {
            DB::table('terrain_harvest_items')->insert(['terrain_code' => $code, 'specialty' => $specialty, 'rarity' => 'rare', 'item_id' => $sample]);
        }
        $page = $this->get('/settings/items')->assertOk()->assertSee('喜びの稲鈴')->assertSee('収穫見本1')
            ->assertSee('収穫地形：森・川')->assertSee('収穫地形：未設定')->assertSee('text-sky-700">レア', false)
            ->assertSee('非売品')->assertSee('喜びの稲鈴の価格を更新')->viewData('items');
        $this->assertSame(50, $page->perPage());
        $this->assertSame(50, $page->count());
        $this->assertSame(504, $page->total());

        foreach ([50, 100, 500] as $size) {
            $page = $this->get('/settings/items?category=harvest&per_page='.$size)->assertOk()
                ->assertDontSee('喜びの稲鈴')->assertDontSee('name="price"', false)->viewData('items');
            $this->assertSame($size, $page->count());
            $this->assertSame(501, $page->total());
            $next = $this->get($page->nextPageUrl())->assertOk()->viewData('items');
            $this->assertSame(2, $next->currentPage());
            $this->assertSame('sample_'.($size + 1), $next->first()->code);
        }
        $this->getJson('/settings/items?per_page=501')->assertUnprocessable()->assertJsonValidationErrors('per_page');
    }

    public function test_fairy_orders_validate_the_quote_and_reserve_a_single_paid_slot(): void
    {
        $buy = $this->fairy(2, 600);
        $this->postJson(self::URL, $buy)->assertUnprocessable();
        $this->addStarter();
        $this->postJson(self::URL, $buy)->assertUnprocessable()->assertJsonValidationErrors('balance');
        $this->postJson(self::URL, $this->topup())->assertOk();
        foreach ([['code' => 'fairy-slot-3'], ['quantity' => 2], ['unit_coins' => 1]] as $invalid) {
            $this->postJson(self::URL, array_replace($buy, $invalid))->assertUnprocessable();
        }
        $this->postJson(self::URL, $buy)->assertOk()->assertJsonPath('entry.balance_after', 1500)->assertJsonPath('pending_character.slot', 2);
        $this->postJson(self::URL, $buy)->assertOk();
        $this->postJson(self::URL, array_replace($buy, ['unit_coins' => 900]))->assertConflict();
        $this->postJson(self::URL, $this->fairy(2, 600))->assertUnprocessable();
        $this->postJson(self::URL, $this->fairy(3, 900))->assertUnprocessable();
        $this->assertDatabaseCount('characters', 2);
        $this->assertDatabaseCount('shop_coin_entries', 2);
        $this->getJson(self::URL.'?kind=item')->assertJsonCount(1, 'data')->assertJsonPath('data.0.product_name', '妖精の追加（2枠目）')
            ->assertJsonPath('data.0.entry.delta', -600);
        $this->getJson(self::URL.'?kind=topup')->assertJsonCount(1, 'data');
        $this->actingAs(User::findOrFail(2))->getJson(self::URL.'/'.$buy['reference'])->assertNotFound();
    }

    public function test_all_nine_fairy_prices_and_the_ten_slot_limit(): void
    {
        $this->addStarter();
        $this->postJson(self::URL, $this->topup('18750'))->assertOk();
        foreach ([600, 900, 1200, 1500, 1800, 2100, 2400, 2700, 3000] as $index => $price) {
            $slot = $index + 2;
            $this->getJson('/api/shop')->assertOk()->assertJsonPath('fairy_offer.price', $price)->assertJsonPath('fairy_offer.slot', $slot);
            $this->postJson(self::URL, $this->fairy($slot, $price))->assertOk();
            DB::table('characters')->where('slot', $slot)->update(['name' => '妖精', 'specialty' => 2]);
        }
        $this->getJson('/api/shop')->assertOk()->assertJsonPath('fairy_offer.price', null)->assertJsonPath('balance', 6300);
        $this->postJson(self::URL, $this->fairy(11, 3000))->assertUnprocessable();
        $this->assertDatabaseCount('characters', 10);
    }

    public function test_fourth_fairy_costs_1200_with_no_prior_fairy_orders_and_stale_prices_cannot_debit(): void
    {
        $this->addStarter();
        $this->postJson(self::URL, $this->topup())->assertOk();
        $oldOffer = $this->getJson('/api/shop')->assertOk()->json('fairy_offer');
        $this->grantFairies([2, 3]);
        $this->getJson('/api/shop')->assertOk()->assertJsonPath('fairy_offer.slot', 4)->assertJsonPath('fairy_offer.price', 1200);
        $this->postJson(self::URL, $this->fairy($oldOffer['slot'], $oldOffer['price']))->assertUnprocessable();
        $this->postJson(self::URL, $this->fairy(4, 600))->assertUnprocessable();
        $this->assertDatabaseCount('characters', 3);
        $this->assertDatabaseCount('shop_orders', 1);
        $this->assertDatabaseCount('shop_coin_entries', 1);

        $buy = $this->fairy(4, 1200);
        $this->postJson(self::URL, $buy)->assertOk()->assertJsonPath('entry.delta', -1200)->assertJsonPath('entry.balance_after', 900);
        $this->postJson(self::URL, $buy)->assertOk()->assertJsonPath('entry.balance_after', 900);
        $this->assertDatabaseCount('characters', 4);
        $this->assertDatabaseCount('shop_coin_entries', 2);
    }

    private function grantFairies(array $slots): void
    {
        foreach ($slots as $slot) {
            DB::table('characters')->insert(['user_id' => 1, 'slot' => $slot, 'village_id' => 8, 'name' => '花', 'specialty' => 2]);
        }
    }

    public function test_price_uses_owned_count_with_a_gap_and_failed_booking_releases_the_new_slot(): void
    {
        $this->addStarter();
        $this->grantFairies([10]);
        $this->getJson('/api/shop')->assertOk()->assertJsonPath('fairy_offer.slot', 2)->assertJsonPath('fairy_offer.price', 900);
        $this->postJson(self::URL, $this->topup())->assertOk();
        ShopCoinEntry::creating(static fn () => throw new \RuntimeException('test write failure'));
        $this->postJson(self::URL, $this->fairy(2, 900))->assertServerError();
        $this->assertDatabaseCount('characters', 2);
        $this->assertDatabaseCount('shop_orders', 1);
        $this->assertDatabaseCount('shop_coin_entries', 1);
    }

    public function test_catalog_has_exact_packs_and_only_saleable_items(): void
    {
        $harvestId = DB::table('item_categories')->where('code', 'harvest')->value('id');
        DB::table('items')->insert(['code' => 'rice', 'name' => '米', 'category_id' => $harvestId, 'shop_price_coins' => 1]);
        $ticketId = DB::table('items')->insertGetId(['code' => 'warehouse_expansion_ticket', 'name' => '蔵ひらきの鍵',
            'category_id' => DB::table('item_categories')->where('code', 'consumable')->value('id')]);
        config(['shop.products.rice' => ['filter' => 'other']]);
        (require database_path('migrations/2026_12_05_070001_register_village_transfer_reset_ticket.php'))->up();
        (require database_path('migrations/2026_12_06_233000_rename_warehouse_and_transfer_items.php'))->up();
        DB::table('items')->where('id', $ticketId)->update(['shop_price_coins' => 80]);
        (require database_path('migrations/2026_12_06_235000_initialize_shop_item_prices.php'))->up();
        $data = $this->getJson('/api/shop')->assertOk()->json();
        $totals = [];
        foreach ($data['packs'] as $p) {
            $totals[] = [$p['amount_jpy'], $p['base_coins'], $p['bonus_percent'], $p['base_coins'] + $p['bonus_coins']];
        }
        $this->assertSame([[160, 100, 0, 100], [480, 300, 0, 300], [800, 500, 0, 500], [1600, 1000, 0, 1000],
            [3200, 2000, 5, 2100], [4800, 3000, 7, 3210], [8000, 5000, 10, 5500], [16000, 10000, 15, 11500],
            [30000, 18750, 20, 22500], [50000, 31250, 25, 39062]], $totals);
        $this->assertSame([50, 90, 130, 80, 100], array_column($data['products'], 'price'));
        $this->assertSame('喜びの稲鈴', $data['products'][0]['name']);
        $ticket = collect($data['products'])->firstWhere('code', 'warehouse_expansion_ticket');
        $this->assertSame('user', $ticket['filter']);
        $this->assertSame('consumable', $ticket['category']);
        $feather = collect($data['products'])->firstWhere('code', 'village_transfer_reset_ticket');
        $this->assertSame('村渡りの羽根', $feather['name']);
        $this->assertSame('consumable', $feather['category']);
        $this->assertSame('user', $feather['filter']);
        $this->postJson(self::URL, $this->topup('300'))->assertOk();
        $this->postJson(self::URL, array_replace($this->bell(), ['code' => $ticket['code'], 'unit_coins' => 80]))
            ->assertOk()->assertJsonPath('entry.delta', -80);
        $this->postJson(self::URL, array_replace($this->bell(), ['code' => $feather['code'], 'unit_coins' => 100]))
            ->assertOk()->assertJsonPath('product_name', '村渡りの羽根')->assertJsonPath('entry.delta', -100)->assertJsonPath('entry.balance_after', 120);
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'item_id' => $feather['id'], 'quantity' => 1]);
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'item_id' => $ticketId, 'quantity' => 1]);
        $this->postJson(self::URL, array_replace($this->bell(), ['code' => 'rice', 'unit_coins' => 1]))->assertUnprocessable();
    }

    public function test_fifty_thousand_yen_pack_credits_the_advertised_whole_coins_once(): void
    {
        // 25%の端数は切り捨て、注文の再送後も履歴・残高・期限別の残数が一致する。
        $request = $this->topup('31250') + ['amount_jpy' => 50000, 'bonus_coins' => 7812];
        $this->postJson(self::URL, $request)->assertOk()
            ->assertJsonPath('amount_jpy', 50000)->assertJsonPath('base_coins', 31250)
            ->assertJsonPath('bonus_percent', 25)->assertJsonPath('bonus_coins', 7812)
            ->assertJsonPath('entry.balance_after', 39062);
        $this->postJson(self::URL, $request)->assertOk();
        $this->getJson('/api/shop')->assertOk()->assertJsonPath('balance', 39062);
        $this->assertDatabaseCount('shop_coin_lots', 1);
        $this->assertDatabaseHas('shop_coin_lots', ['remaining' => 39062]);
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
        $this->getJson('/api/shop')->assertOk()->assertJsonPath('products.0.owned_quantity', 0);
        $buy = $this->bell(2);
        $this->postJson(self::URL, $buy)->assertOk()->assertJsonPath('entry.delta', -100);
        $this->getJson('/api/shop')->assertOk()->assertJsonPath('products.0.owned_quantity', 2);
        $this->actingAs(User::findOrFail(2))->getJson('/api/shop')->assertJsonPath('products.0.owned_quantity', 0);
        $this->actingAs(User::findOrFail(1));
        $this->postJson(self::URL, $buy)->assertOk();
        $this->getJson('/api/shop')->assertJsonPath('balance', 2000);
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'quantity' => 2]);
        DB::table('items')->where('code', $buy['code'])->update(['name' => '後日の品名', 'shop_price_coins' => 75]);
        $this->getJson(self::URL.'?kind=item')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_name', '喜びの稲鈴')->assertJsonPath('data.0.unit_coins', 50);
        $this->postJson(self::URL, $this->bell())->assertUnprocessable();
        $this->postJson(self::URL, array_replace($buy, ['quantity' => 3]))->assertConflict();
        $this->postJson(self::URL, array_replace($buy, ['unit_coins' => 75]))->assertConflict();
        $this->postJson(self::URL, $buy)->assertOk()->assertJsonPath('unit_coins', 50);
        $this->assertDatabaseCount('shop_coin_entries', 2);
    }

    public function test_unpriced_product_becomes_purchasable_only_after_admin_sets_its_price(): void
    {
        config(['settings.username' => 'admin', 'settings.password' => 'test']);
        $this->withBasicAuth('admin', 'test')->withoutVite();
        $code = 'village_transfer_reset_ticket';
        $id = DB::table('items')->insertGetId(['code' => $code, 'name' => '村渡りの羽根',
            'category_id' => DB::table('item_categories')->where('code', 'consumable')->value('id')]);
        $this->get('/settings/items')->assertOk()->assertSee('村渡りの羽根の価格を更新');
        $this->getJson('/api/shop')->assertOk()->assertJsonMissing(['code' => $code]);
        $this->postJson(self::URL, $this->topup('100'))->assertOk();
        $order = array_replace($this->bell(), ['code' => $code, 'unit_coins' => 85]);
        $this->postJson(self::URL, $order)->assertUnprocessable();
        $this->put("/settings/items/$id/price", ['price' => 85, 'expected_price' => ''])->assertRedirect();
        $this->putJson("/settings/items/$id/price", ['price' => 90, 'expected_price' => null])->assertJsonValidationErrors('price');
        $this->getJson('/api/shop')->assertOk()->assertJsonFragment(['code' => $code, 'price' => 85]);
        $this->postJson(self::URL, $order)->assertOk()->assertJsonPath('entry.delta', -85);
    }

    public function test_admin_price_changes_apply_to_new_orders_and_preserve_existing_receipts(): void
    {
        config(['settings.username' => 'admin', 'settings.password' => 'test']);
        $this->withBasicAuth('admin', 'test');
        $this->postJson(self::URL, $this->topup())->assertOk();
        $first = $this->bell();
        $this->postJson(self::URL, $first)->assertOk()->assertJsonPath('unit_coins', 50);

        $id = DB::table('items')->where('code', $first['code'])->value('id');
        $url = "/settings/items/$id/price";
        $query = '?category=consumable&per_page=100&page=1';
        $this->put($url.$query, ['expected_price' => 50, 'price' => 65])
            ->assertRedirect('/settings/items'.$query);
        $this->getJson('/api/shop')->assertOk()->assertJsonPath('products.0.price', 65);
        $this->putJson($url, ['expected_price' => 50, 'price' => 100])->assertUnprocessable();
        foreach ([0, '1.5', 4294967296] as $invalid) {
            $this->putJson($url, ['expected_price' => 65, 'price' => $invalid])->assertJsonValidationErrors('price');
        }
        $this->postJson(self::URL, $this->bell())->assertUnprocessable();
        $this->postJson(self::URL, $first)->assertOk()->assertJsonPath('unit_coins', 50);
        $this->postJson(self::URL, array_replace($this->bell(2), ['unit_coins' => 65]))->assertOk()
            ->assertJsonPath('entry.delta', -130);
        $this->getJson(self::URL.'?kind=item')->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.unit_coins', 65)->assertJsonPath('data.1.unit_coins', 50);

        $nonSale = DB::table('items')->insertGetId(['code'=>'not_for_sale', 'name'=>'非売品',
            'category_id'=>DB::table('item_categories')->where('code','consumable')->value('id')]);
        $this->putJson("/settings/items/$nonSale/price", ['price'=>10, 'expected_price'=>10])->assertNotFound();
        $this->assertDatabaseHas('items', ['id' => $nonSale, 'shop_price_coins' => null]);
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
        $this->addStarter();
        $this->grantFairies([2, 3]);
        $this->postJson(self::URL, $this->topup('3000'))->assertOk();
        // 2件分の残高があっても、別々の取引番号で同時に買える4体目は1体だけ。
        $this->race([$this->fairy(4, 1200), $this->fairy(4, 1200)], 1);
        $this->assertDatabaseCount('characters', 4);
        $this->assertSame(2010, app(ShopCheckout::class)->balance(1));
        $this->assertSame(1, DB::table('shop_coin_entries')->where('delta', -1200)->count());
        // 残高に余裕があっても、期間内で残り1回のセットを同時に購入できるのは1件だけ。
        $offer = $this->starterBundles()[0];
        $this->race([$this->bundleIntent($offer), $this->bundleIntent($offer)], 1);
        $this->assertSame(1710, app(ShopCheckout::class)->balance(1));
        $this->assertSame(1, DB::table('shop_orders')->where('kind', 'bundle')->count());
        $this->assertEquals(13, DB::table('user_items')->where('user_id', 1)->sum('quantity'));
        config(['settings.username' => 'admin', 'settings.password' => 'test']);
        $this->withBasicAuth('admin', 'test')->put('/settings/shop-gachas/1', $this->gachaSettings(190))->assertRedirect();
        $gacha = $this->getJson('/api/shop')->json('gachas.0');
        $ten = $this->drawIntent($gacha, 10);
        $this->race([$ten, $ten], 2);
        $this->assertSame(0, app(ShopCheckout::class)->balance(1));
        $this->assertSame(1, DB::table('shop_orders')->where('kind', 'gacha')->count());
        $this->assertEquals(23, DB::table('user_items')->where('user_id', 1)->sum('quantity'));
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

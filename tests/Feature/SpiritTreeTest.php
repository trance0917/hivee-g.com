<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use App\Services\WarehouseStock;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\WorldFixture;
use Tests\TestCase;

final class SpiritTreeTest extends TestCase
{
    use WorldFixture { setUp as prepareWorld; }

    private const HOME = '/api/villages/home/spirit-tree';
    private const AWAY = '/api/villages/away/spirit-tree';
    private const OFFER = self::HOME.'/offerings';
    private const HISTORY = self::HOME.'/history';

    private int $rice;
    private int $reed;

    protected function setUp(): void
    {
        // 遠征用の並列試験DBを使わず、倉庫を再現するインメモリDBだけで実行する。
        if (getenv('EXPEDITION_TEST_SOCKET')) {
            $this->markTestSkipped('精霊樹の試験にはインメモリSQLiteを使用します。');
        }
        $this->prepareWorld();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Schema::table('users', fn (Blueprint $t) => $t->uuid('village_transfer_token')->nullable());
        Schema::table('villages', function (Blueprint $t) {
            $t->unsignedInteger('level')->default(1);
            $t->unsignedBigInteger('exp')->default(0);
            $t->timestamps();
        });
        (require database_path('migrations/2026_12_19_010000_create_spirit_tree_events.php'))->up();
        (require database_path('migrations/2026_12_26_051000_create_terrain_blessings.php'))->up();
        (require database_path('migrations/2026_12_26_070000_expand_blessing_rewards.php'))->up();

        // 共通の遠征試験では米が全グレードを兼ねている。奉納の試験では品目に別々の単価を持たせる。
        $this->rice = DB::table('items')->where('code', 'rice')->sole()->id;
        $this->reed = DB::table('items')->where('code', 'reed')->sole()->id;
        DB::table('items')->where('id', $this->rice)->update(['rarity' => 'normal']);
        DB::table('items')->where('id', $this->reed)->update(['rarity' => 'rare']);
        config([
            'village.offering.enabled' => true,
            'village.offering.exp' => ['normal' => 10, 'rare' => 30, 'super_rare' => 100, 'epic' => 300],
            'village.offering.preference_percent' => 100,
            'village.offering.special_percent' => 100,
        ]);
    }

    private function offer(int $quantity = 1): array
    {
        return [
            'reference' => (string) Str::uuid(),
            'previous_transfer' => null,
            'next_milestone' => (intdiv((int) DB::table('villages')->where('id', 1)->value('level'), 5) + 1) * 5,
            'items' => [['item_id' => $this->rice, 'quantity' => $quantity, 'unit_exp' => 10]],
        ];
    }

    private function signIn(int $id): void
    {
        // 同じHTTPテスト中にユーザーや所属を変更しても、前の認証情報を残さない。
        auth()->forgetGuards();
        $this->actingAs(User::findOrFail($id));
    }

    public function test_guest_cannot_read_the_tree_or_use_the_warehouse(): void
    {
        auth()->forgetGuards();
        foreach ([self::HOME, self::HISTORY, self::OFFER] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
        $this->postJson(self::OFFER, $this->offer())->assertUnauthorized();
    }

    public function test_blessings_include_the_center_use_terrain_weights_and_do_not_allow_reoffering(): void
    {
        // 中心の平地、墓2、平地1、農地1、川2。7枚の票を確認し、乱数のばらつきに依存しない。
        foreach (['grave' => '墓', 'farm' => '農地', 'river' => '川'] as $code => $name) {
            DB::table('terrains')->insert(compact('code', 'name'));
            DB::table('items')->insert(['code' => 'blessing_'.$code, 'name' => $name.'の祝福', 'category_id' => 1]);
        }
        foreach (['grave', 'grave', 'plain', 'farm', 'river', 'river'] as $n => $terrain) {
            DB::table('villages')->insert(['hex_id' => 'land'.$n, 'name' => '土地', 'terrain_code' => $terrain, 'center_village_id' => 1]);
        }
        $lands = collect($this->getJson(self::OFFER)->assertOk()->json('blessings.lands'))->pluck('cells', 'code');
        $this->assertEquals(['blessing_grave' => 2, 'blessing_plain' => 2, 'blessing_farm' => 1, 'blessing_river' => 2], $lands->all());
        DB::table('items')->where('id', $this->rice)->update(['rarity' => 'epic']);
        DB::table('items')->where('id', $this->reed)->update(['rarity' => 'super_rare']);
        WarehouseStock::change(1, $this->rice, 2);
        WarehouseStock::change(1, $this->reed, 3);
        $payload = $this->offer(2);
        $payload['items'][0]['unit_exp'] = 300;
        $payload['items'][] = ['item_id' => $this->reed, 'quantity' => 3, 'unit_exp' => 100];
        $result = $this->postJson(self::OFFER, $payload)->assertOk()->json('blessings');
        $this->assertSame(26, array_sum(array_column($result['received'], 'quantity')));
        $this->assertSame($result, $this->postJson(self::OFFER, $payload)->assertOk()->json('blessings'));
        $this->assertSame(26, WarehouseStock::used(1));
        $this->getJson(self::OFFER)->assertJsonCount(0, 'items');
        $this->assertSame(26, DB::table('user_blessings')->sum('total'));
    }

    public function test_missing_rewards_are_granted_once_after_configuration_even_if_stock_is_gone(): void
    {
        // 報酬が後から決まっても、最初の達成を失わず同じ段階を二重に渡さない。
        DB::table('items')->where('id', $this->rice)->update(['rarity' => 'epic']);
        WarehouseStock::change(1, $this->rice, 5);
        $payload = $this->offer(3);
        $payload['items'][0]['unit_exp'] = 300;
        $this->postJson(self::OFFER, $payload)->assertOk()->assertJsonCount(0, 'blessings.gifts');
        $material = DB::table('items')->where('code', 'blessing_plain')->value('id');
        WarehouseStock::change(1, $material, -30);
        $url = '/settings/blessings';
        $this->withoutVite();
        config(['settings.username' => 'admin', 'settings.password' => 'secret']);
        $this->get($url)->assertUnauthorized();
        $this->withBasicAuth('admin', 'secret')->get($url)->assertOk()->assertSee('祝福の累計報酬');
        foreach ([10,30] as $threshold) {
            $this->put($url.'/'.$threshold, ['coins' => 0, 'items' => [['item_id' => $this->reed, 'quantity' => 2]]])->assertRedirect();
        }
        $this->put($url.'/11', ['coins' => 0, 'items' => []])->assertNotFound();
        $this->putJson($url.'/50', ['coins' => 0, 'items' => [['item_id' => $this->reed, 'quantity' => 0]]])->assertUnprocessable();
        foreach ([2, 0] as $gifts) {
            $payload['reference'] = (string) Str::uuid();
            $payload['items'][0]['quantity'] = 1;
            $this->postJson(self::OFFER, $payload)->assertOk()->assertJsonCount($gifts, 'blessings.gifts');
        }
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'item_id' => $this->reed, 'quantity' => 4]);
        $this->getJson(self::OFFER)->assertJsonPath('blessings.lands.0.total', 50)
            ->assertJsonPath('blessings.lands.0.awarded', [10,30]);
    }

    public function test_blessing_bundle_and_coins_only_are_granted_once_per_milestone(): void
    {
        // 同時達成は各段階の明細を残し、無償コインだけを合算して記帳する。
        foreach (['2026_12_05_020000_create_shop_transactions', '2026_12_07_090000_create_shop_gachas',
            '2026_12_20_030000_add_shop_settlement'] as $file) {
            (require database_path("migrations/$file.php"))->up();
        }
        config(['settings.username' => 'admin', 'settings.password' => 'secret']);
        $this->withBasicAuth('admin', 'secret');
        $url = '/settings/blessings/';
        $bundle = ['coins' => 100, 'items' => [
            ['item_id' => $this->reed, 'quantity' => 3], ['item_id' => $this->rice, 'quantity' => 4],
        ]];
        $this->putJson($url.'10', $bundle)->assertOk();
        $this->putJson($url.'30', ['coins' => 25, 'items' => []])->assertOk();
        foreach ([
            ['coins' => -1], ['coins' => 1000001], ['coins' => 1.5],
            ['items' => array_fill(0, 2, $bundle['items'][0])],
            ['items' => [['item_id' => 999999, 'quantity' => 1]]],
        ] as $invalid) {
            $this->putJson($url.'10', $invalid + $bundle)->assertUnprocessable();
        }
        $this->getJson(self::OFFER)->assertOk()->assertJsonPath('blessings.rewards.0.coins', 100)
            ->assertJsonPath('blessings.rewards.0.items.0.item_id', $this->reed)
            ->assertJsonPath('blessings.rewards.0.items.1.quantity', 4);
        DB::table('items')->where('id', $this->rice)->update(['rarity' => 'epic']);
        WarehouseStock::change(1, $this->rice, 3);
        $payload = $this->offer(3);
        $payload['items'][0]['unit_exp'] = 300;
        $receipt = $this->postJson(self::OFFER, $payload)->assertOk()->assertJsonCount(2, 'blessings.gifts')
            ->assertJsonCount(2, 'blessings.gifts.0.items')->assertJsonPath('blessings.gifts.0.coins', 100)
            ->assertJsonPath('blessings.gifts.1.coins', 25)->json('blessings');
        $this->putJson($url.'10', ['coins' => 0, 'items' => []])->assertOk();
        $this->assertDatabaseMissing('blessing_reward_items', ['threshold' => 10]);
        $this->postJson(self::OFFER, $payload)->assertOk()->assertJsonPath('blessings', $receipt);
        $this->putJson($url.'10', $bundle)->assertOk();
        $payload['reference'] = (string) Str::uuid();
        $payload['items'][0]['quantity'] = 1;
        $this->postJson(self::OFFER, $payload)->assertOk()->assertJsonCount(0, 'blessings.gifts');
        $this->assertDatabaseHas('user_items', ['user_id'=>1, 'item_id'=>$this->rice, 'quantity'=>3]);
        $this->assertDatabaseHas('user_items', ['user_id'=>1, 'item_id'=>$this->reed, 'quantity'=>3]);
        $this->assertDatabaseCount('shop_coin_entries', 1);
        $this->assertDatabaseHas('shop_coin_entries', ['user_id'=>1, 'delta'=>125, 'balance_after'=>125, 'paid_balance_after'=>0]);
        $this->assertDatabaseCount('shop_coin_lots', 0);
    }

    public function test_blessing_upgrade_preserves_the_old_item_and_quantity(): void
    {
        // 旧設定がある状態で差分マイグレーションを往復しても内容を維持する。
        $migration = require database_path('migrations/2026_12_26_070000_expand_blessing_rewards.php');
        $migration->down();
        DB::table('blessing_rewards')->where('threshold', 100)->update(['item_id'=>$this->reed, 'quantity'=>7]);
        $migration->up();
        $this->assertDatabaseHas('blessing_reward_items', ['threshold'=>100, 'item_id'=>$this->reed, 'quantity'=>7]);
        $this->assertDatabaseHas('blessing_rewards', ['threshold'=>100, 'coins'=>0]);
    }

    public function test_reservations_and_ineligible_items_cannot_be_offered(): void
    {
        WarehouseStock::change(1, $this->rice, 4);
        DB::table('user_items')->where('item_id', $this->rice)->update(['reserved_quantity' => 3]);
        $other = DB::table('items')->insertGetId(['code' => 'test_other', 'category_id' => 3, 'name' => 'その他の品']);
        WarehouseStock::change(1, $other, 1);

        $this->getJson(self::OFFER)->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.item_id', $this->rice)->assertJsonPath('items.0.available', '1')
            ->assertJsonPath('items.0.unit_exp', 10);
        $this->postJson(self::OFFER, $this->offer(2))->assertConflict();
        $forbidden = $this->offer();
        $forbidden['items'][0]['item_id'] = $other;
        $this->postJson(self::OFFER, $forbidden)->assertConflict();
        $this->assertSame(5, WarehouseStock::used(1));
        $this->assertDatabaseCount('spirit_tree_events', 0);
    }

    public function test_multi_item_offering_moves_stock_and_exp_only_once_and_preserves_the_receipt(): void
    {
        WarehouseStock::change(1, $this->rice, 49);
        WarehouseStock::change(1, $this->reed, 1);
        DB::table('user_items')->where('item_id', $this->rice)->update(['reserved_quantity' => 2]);
        $payload = $this->offer(47);
        $payload['items'][] = ['item_id' => $this->reed, 'quantity' => 1, 'unit_exp' => 30];

        // 47 × 10 + 30 でちょうどLv2。通信切断による再送でも、消費・EXP・村人への通知は一度だけ。
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $result = $this->postJson(self::OFFER, $payload)->assertOk()->assertJson([
                'ok' => true, 'total_exp' => 500, 'tree_exp' => 500, 'quantity' => 48, 'before_level' => 1, 'after_level' => 2,
                'usage' => ['capacity' => 200],
            ]);
            // 再送時に抽選をやり直さず、倉庫の残量にも同じ祝福だけを含める。
            $first ??= $result->json('blessings');
            $this->assertSame($first, $result->json('blessings'));
            $this->assertSame(2 + array_sum(array_column($first['received'], 'quantity')), $result->json('usage.used'));
        }
        $payload['items'][0]['quantity'] = 46;
        $this->postJson(self::OFFER, $payload)->assertConflict();
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'item_id' => $this->rice, 'quantity' => 2, 'reserved_quantity' => 2]);
        $this->assertDatabaseMissing('user_items', ['user_id' => 1, 'item_id' => $this->reed]);
        $this->assertDatabaseHas('villages', ['id' => 1, 'level' => 2, 'exp' => 500]);
        $this->assertDatabaseHas('villages', ['id' => 2, 'level' => 1, 'exp' => 0]);
        $this->assertDatabaseCount('spirit_tree_events', 2);
        $this->assertSame(2, DB::table('notifications')->where('notification_type', Notification::TYPE_VILLAGE_LEVEL)->count());

        // マスタ改名後も、当時奉納した品名と単価で履歴を確認できる。
        DB::table('items')->where('id', $this->rice)->update(['name' => '新名称']);
        $this->getJson(self::HISTORY.'?filter=offerings')->assertOk()->assertJsonCount(1, 'events')
            ->assertJsonPath('events.0.kind', 'offering')->assertJsonCount(2, 'events.0.items')
            ->assertJsonFragment(['name' => '米', 'quantity' => 47, 'unit_exp' => 10]);
        $this->getJson(self::HISTORY.'?filter=all')->assertOk()->assertJsonCount(2, 'events');

        // 村外に公開するのは成長の節目だけ。個人名や奉納明細を含めない。
        DB::table('users')->where('id', 2)->update(['village_id' => 2]);
        $this->signIn(2);
        $this->getJson(self::HISTORY)->assertOk()->assertJsonCount(1, 'events')
            ->assertJsonPath('events.0.kind', 'level_up')->assertJsonPath('events.0.after_level', 2)
            ->assertJsonMissingPath('events.0.name')->assertJsonMissingPath('events.0.items');
        $this->getJson(self::HISTORY.'?filter=offerings')->assertForbidden();
        $this->getJson(self::HISTORY.'?filter=all')->assertForbidden();
        $this->getJson(self::HISTORY.'?mine=1')->assertForbidden();
        $this->getJson(self::HOME)->assertOk()->assertJsonMissingPath('exp')->assertJsonMissingPath('preferences');
    }

    public function test_stale_or_invalid_request_never_partially_spends_stock(): void
    {
        WarehouseStock::change(1, $this->reed, 1);
        WarehouseStock::change(1, $this->rice, 1);
        $payload = $this->offer();
        $payload['items'][] = $payload['items'][0];
        $this->postJson(self::OFFER, $payload)->assertUnprocessable();
        $this->postJson(self::OFFER, $this->offer(0))->assertUnprocessable();
        $this->postJson(self::OFFER, $this->offer(10000))->assertUnprocessable();

        // 片方だけ在庫不足、または確認時と異なる単価でも一括して取り消す。
        $payload['items'][0] = ['item_id' => $this->reed, 'quantity' => 1, 'unit_exp' => 30];
        $payload['items'][1]['quantity'] = 2;
        $this->postJson(self::OFFER, $payload)->assertConflict();
        $payload['items'][1]['quantity'] = 1;
        $payload['items'][1]['unit_exp'] = 999;
        $this->postJson(self::OFFER, $payload)->assertConflict();
        $this->assertSame(2, WarehouseStock::used(1));
        $this->assertDatabaseHas('villages', ['id' => 1, 'exp' => 0]);
        $this->assertDatabaseCount('spirit_tree_events', 0);
    }

    public function test_achievements_belong_to_each_resident_and_village_even_after_rejoining(): void
    {
        DB::table('village_mastery_contributions')->insert([
            ['home_id' => 1, 'user_id' => 1, 'contribution_bps' => 140],
            ['home_id' => 1, 'user_id' => 2, 'contribution_bps' => 800],
        ]);
        WarehouseStock::change(1, $this->rice, 5);
        WarehouseStock::change(2, $this->rice, 1);
        $this->postJson(self::OFFER, $this->offer(2))->assertOk();
        $this->signIn(2);
        $this->postJson(self::OFFER, $this->offer())->assertOk();

        // 移籍元での本人の功績だけは確認できる。妖精を残しても奉納権は残らない。
        DB::table('users')->where('id', 1)->update(['village_id' => 2, 'village_transfer_token' => (string) Str::uuid()]);
        $this->signIn(1);
        $this->getJson(self::HOME)->assertOk()->assertJsonPath('is_home', false)
            ->assertJson(['achievements' => ['mastery' => 1.4, 'quantity' => 2, 'total_exp' => 20, 'count' => 1]]);
        $this->getJson(self::AWAY)->assertOk()->assertJsonPath('achievements.total_exp', 0);
        $this->getJson(self::OFFER)->assertForbidden();
        $this->postJson(self::OFFER, $this->offer())->assertForbidden();

        // 出戻りでも移籍前に開いた確認画面は無効。最新の所属で再確認後に以前の続きから積み上げる。
        $transfer = (string) Str::uuid();
        DB::table('users')->where('id', 1)->update(['village_id' => 1, 'village_transfer_token' => $transfer]);
        $this->signIn(1);
        $this->postJson(self::OFFER, $this->offer())->assertConflict();
        $this->getJson(self::OFFER)->assertOk()->assertJsonPath('previous_transfer', $transfer);
        $payload = $this->offer();
        $payload['previous_transfer'] = $transfer;
        $this->postJson(self::OFFER, $payload)->assertOk();
        $this->getJson(self::HOME)->assertOk()->assertJsonPath('exp', 40)
            ->assertJson(['achievements' => ['mastery' => 1.4, 'quantity' => 3, 'total_exp' => 30, 'count' => 2]]);
        $history = $this->getJson(self::HISTORY.'?filter=offerings&mine=1')->assertOk()
            ->assertJsonCount(2, 'events')->assertJsonPath('events.0.quantity', 1);
        $this->getJson(self::HISTORY.'?filter=offerings&mine=1&before='.$history->json('events.0.id'))
            ->assertOk()->assertJsonCount(1, 'events')->assertJsonPath('events.0.quantity', 2);
    }

    public function test_milestone_pages_ignore_offerings_and_new_growth_between_requests(): void
    {
        // 同時刻の複数記録でもIDで並べ、ページ送りの間に増えた節目で既読行を重複させない。
        $milestone = [
            'village_id' => 1, 'kind' => 'level_up', 'importance' => 2, 'created_at' => now(),
        ];
        for ($level = 1; $level <= 21; $level++) {
            DB::table('spirit_tree_events')->insert($milestone + ['before_level' => $level, 'after_level' => $level + 1]);
        }
        WarehouseStock::change(1, $this->rice, 1);
        $this->postJson(self::OFFER, $this->offer())->assertOk();
        $page = $this->getJson(self::HISTORY)->assertOk()->assertJsonCount(20, 'events')
            ->assertJsonPath('events.0.after_level', 22)->assertJsonPath('events.19.after_level', 3);
        $cursor = $page->json('next_before');
        $this->assertSame($page->json('events.19.id'), $cursor);
        DB::table('spirit_tree_events')->insert($milestone + ['before_level' => 22, 'after_level' => 23]);
        $this->getJson(self::HISTORY.'?before='.$cursor)->assertOk()->assertJsonCount(1, 'events')
            ->assertJsonPath('events.0.after_level', 2)->assertJsonPath('next_before', null);
    }

    public function test_disabled_or_missing_trees_do_not_consume_items(): void
    {
        WarehouseStock::change(1, $this->rice, 1);
        config(['village.offering.enabled' => false]);
        $this->postJson(self::OFFER, $this->offer())->assertConflict();
        config(['village.offering.enabled' => true]);
        // 地形が入村可でも、村単位の上書きがあれば精霊樹へのアクセスを許可しない。
        DB::table('villages')->where('id', 1)->update(['is_developable' => false]);
        $this->getJson(self::HOME)->assertNotFound();
        $this->getJson(self::HISTORY)->assertNotFound();
        $this->postJson(self::OFFER, $this->offer())->assertConflict();
        $this->assertSame(1, WarehouseStock::used(1));
        $this->assertDatabaseCount('spirit_tree_events', 0);
    }

    public function test_level_five_counts_contributions_across_residents_but_keeps_sources_and_grades_separate(): void
    {
        // Lv1からLv4で積み上げた分だけで判定し、同条件のLv10には持ち越さない。
        foreach ([5, 10] as $level) {
            DB::table('spirit_tree_requirements')->insert([
                'level' => $level, 'updated_at' => now(),
                'requirements' => json_encode(['harvest' => ['epic' => 2], 'boss' => ['epic' => 2]], JSON_THROW_ON_ERROR),
            ]);
        }
        $this->getJson(self::HOME)->assertOk()->assertJsonPath('goal.level', 5)
            ->assertJsonPath('goal.target_exp', 2600)->assertJsonCount(2, 'goal.rows');
        $ore = DB::table('items')->where('code', 'iron_ore')->sole()->id;
        $pearl = DB::table('items')->where('code', 'boss_shio_3')->sole()->id;
        $soul = DB::table('items')->where('code', 'boss_yuki_7')->sole()->id;
        $coral = DB::table('items')->where('code', 'boss_shio_2')->sole()->id;
        DB::table('items')->whereIn('id', [$this->rice, $this->reed])->update(['rarity' => 'epic']);
        DB::table('items')->where('id', $ore)->update(['rarity' => 'super_rare']);
        WarehouseStock::change(1, $this->rice, 1);
        WarehouseStock::change(1, $this->reed, 1);
        WarehouseStock::change(1, $ore, 21);
        WarehouseStock::change(1, $pearl, 1);
        WarehouseStock::change(1, $coral, 1);
        $choices = collect($this->getJson(self::OFFER)->assertOk()->json('items'))->keyBy('item_id');
        $this->assertSame('harvest', $choices[$this->rice]['source']);
        $this->assertSame('boss', $choices[$pearl]['source']);
        $this->assertSame(0, $choices[$pearl]['unit_exp']);
        $this->assertFalse($choices->has($coral));

        // 別名のエピック収穫物2点は合算。EXPを多めに納めても、ボス素材の枠が残ればLv4で止まる。
        $harvest = $this->offer();
        $harvest['items'] = [
            ['item_id' => $this->rice, 'quantity' => 1, 'unit_exp' => 300],
            ['item_id' => $this->reed, 'quantity' => 1, 'unit_exp' => 300],
            ['item_id' => $ore, 'quantity' => 21, 'unit_exp' => 100],
        ];
        $this->postJson(self::OFFER, $harvest)->assertOk()->assertJson([
            'before_level' => 1, 'after_level' => 4, 'total_exp' => 2700, 'tree_exp' => 2600,
        ]);
        $rows = $this->getJson(self::HOME)->assertOk()->assertJsonPath('exp', 2600)->json('goal.rows');
        $this->assertEqualsCanonicalizing([
            ['source' => 'harvest', 'rarity' => 'epic', 'required' => 2, 'offered' => 2],
            ['source' => 'boss', 'rarity' => 'epic', 'required' => 2, 'offered' => 0],
        ], $rows);
        $boss = $this->offer();
        $boss['items'] = [['item_id' => $coral, 'quantity' => 1, 'unit_exp' => 0]];
        $this->postJson(self::OFFER, $boss)->assertConflict();
        $boss['items'][0]['item_id'] = $pearl;
        $this->postJson(self::OFFER, $boss)->assertOk()->assertJsonPath('after_level', 4);

        // 残り1点に対して別名のボス素材を2点同時に納めても、片方だけ消費しない。
        WarehouseStock::change(2, $pearl, 1);
        WarehouseStock::change(2, $soul, 1);
        $this->signIn(2);
        $boss['reference'] = (string) Str::uuid();
        $boss['items'][] = ['item_id' => $soul, 'quantity' => 1, 'unit_exp' => 0];
        $this->postJson(self::OFFER, $boss)->assertConflict();
        $this->assertSame(2, WarehouseStock::used(2));
        array_shift($boss['items']);
        $this->postJson(self::OFFER, $boss)->assertOk()->assertJson([
            'before_level' => 4, 'after_level' => 5, 'total_exp' => 0, 'tree_exp' => 0,
        ]);
        $next = $this->getJson(self::HOME)->assertOk()->assertJsonPath('exp', 2600)->assertJsonPath('goal.level', 10);
        $this->assertSame([0, 0], array_column($next->json('goal.rows'), 'offered'));
        $this->assertSame(1, $this->withoutBlessings(2));
    }

    public function test_large_offering_does_not_skip_a_later_configured_milestone(): void
    {
        // Lv5の指定がなくても、Lv1時点の収穫物はLv10の必要数に充当しない。
        DB::table('spirit_tree_requirements')->insert([
            'level' => 10, 'updated_at' => now(),
            'requirements' => json_encode(['harvest' => ['epic' => 1]], JSON_THROW_ON_ERROR),
        ]);
        DB::table('items')->where('id', $this->rice)->update(['rarity' => 'epic']);
        WarehouseStock::change(1, $this->rice, 31);
        $payload = $this->offer(30);
        $payload['items'][0]['unit_exp'] = 300;
        $this->postJson(self::OFFER, $payload)->assertOk()->assertJsonPath('after_level', 9)
            ->assertJsonPath('tree_exp', 8100);
        $this->getJson(self::HOME)->assertOk()->assertJsonPath('goal.level', 10)->assertJsonPath('goal.rows.0.offered', 0);
        // 別の人が節目を通過したとき、以前の確認画面のまま次の条件に消費しない。
        $this->postJson(self::OFFER, $payload)->assertOk()->assertJsonPath('tree_exp', 8100);
        $payload['reference'] = (string) Str::uuid();
        $payload['items'][0]['quantity'] = 1;
        $this->postJson(self::OFFER, $payload)->assertConflict();
        $this->assertSame(301, WarehouseStock::used(1)); // 残り1個とエピック30個分の祝福。
        $payload['next_milestone'] = 10;
        $this->postJson(self::OFFER, $payload)->assertOk()->assertJsonPath('after_level', 10);
    }

    public function test_personal_credit_continues_in_full_when_reaching_and_after_reaching_level_100(): void
    {
        // 残り5EXPで20EXP分の素材を奉納。精霊樹の成長だけを上限で止める。
        $cap = config('progression.spirit_tree.100');
        DB::table('villages')->where('id', 1)->update(['level' => 99, 'exp' => $cap - 5]);
        WarehouseStock::change(1, $this->rice, 3);
        $this->getJson(self::OFFER)->assertOk()->assertJsonPath('remaining_exp', 5);
        $first = $this->offer(2);
        $this->postJson(self::OFFER, $first)->assertOk()->assertJson([
            'before_level' => 99, 'after_level' => 100, 'total_exp' => 20, 'tree_exp' => 5,
        ]);
        $this->getJson(self::OFFER)->assertOk()->assertJsonPath('enabled', true)->assertJsonPath('remaining_exp', 0);
        $this->postJson(self::OFFER, $this->offer())->assertOk()->assertJson([
            'before_level' => 100, 'after_level' => 100, 'total_exp' => 10, 'tree_exp' => 0,
        ]);

        // 初回の再送は到達時の内訳を返し、功績も通知も増やさない。
        $this->postJson(self::OFFER, $first)->assertOk()->assertJsonPath('tree_exp', 5);
        $this->getJson(self::HOME)->assertOk()->assertJsonPath('exp', $cap)->assertJsonPath('next_exp', null)
            ->assertJson(['achievements' => ['quantity' => 3, 'total_exp' => 30, 'count' => 2]]);
        $this->getJson(self::HISTORY.'?filter=offerings')->assertOk()->assertJsonCount(2, 'events')
            ->assertJsonPath('events.0.tree_exp', 0)->assertJsonPath('events.0.total_exp', 10)
            ->assertJsonPath('events.1.tree_exp', 5)->assertJsonPath('events.1.total_exp', 20);
        $this->getJson(self::HISTORY)->assertOk()->assertJsonCount(1, 'events');
        $this->assertSame(2, DB::table('notifications')->where('notification_type', Notification::TYPE_VILLAGE_LEVEL)->count());
        $this->assertSame(0, $this->withoutBlessings(1));
    }

    public function test_five_day_preferences_are_shared_across_villages_without_duplicate_materials(): void
    {
        // 収穫枠が重複する4種類を用意し、どちらが特別枠に選ばれても検証できるようにする。
        config(['village.offering.preference_percent' => 120, 'village.offering.special_percent' => 150]);
        $ids = [
            'normal' => $this->rice, 'rare' => $this->reed,
            'super_rare' => DB::table('items')->where('code', 'iron_ore')->sole()->id,
            'epic' => DB::table('items')->where('code', 'mugwort')->sole()->id,
        ];
        foreach ($ids as $rarity => $id) {
            DB::table('items')->where('id', $id)->update(['rarity' => $rarity]);
            DB::table('terrain_harvest_items')->where('rarity', $rarity)->update(['item_id' => $id]);
            WarehouseStock::change(1, $id, 1);
        }
        $preferences = $this->getJson(self::HOME)->assertOk()->assertJsonCount(4, 'preferences')->json('preferences');
        $this->assertEqualsCanonicalizing(array_values($ids), array_column($preferences, 'item_id'));
        $this->assertEqualsCanonicalizing([120, 120, 120, 150], array_column($preferences, 'percent'));
        $special = collect($preferences)->sole('percent', 150);
        $this->assertContains($special['item_id'], [$ids['super_rare'], $ids['epic']]);
        $cutoff = Carbon::parse($special['ends_at']);
        $this->assertSame('00:00:00+09:00', $cutoff->format('H:i:sP'));
        $choices = $this->getJson(self::OFFER)->assertOk()->assertJsonPath('preferences', $preferences)
            ->assertJsonCount(4, 'items')->json('items');
        $receipt = $this->offer();
        $receipt['items'] = [];
        foreach ($ids as $rarity => $id) {
            $percent = $special['item_id'] === $id ? 150 : 120;
            $unit = intdiv(config('village.offering.exp.'.$rarity) * $percent, 100);
            $this->assertSame($unit, collect($choices)->sole('item_id', $id)['unit_exp']);
            $receipt['items'][] = ['item_id' => $id, 'quantity' => 1, 'unit_exp' => $unit];
        }
        $this->postJson(self::OFFER, $receipt)->assertOk()
            ->assertJsonPath('total_exp', array_sum(array_column($receipt['items'], 'unit_exp')));

        // 別の村でも同じ4枠。再抽選後に同じ品が選ばれても、切替期限は5日先に更新される。
        DB::table('users')->where('id', 2)->update(['village_id' => 2]);
        $this->signIn(2);
        $this->travelTo($cutoff->copy()->subSecond());
        $this->getJson(self::AWAY)->assertOk()->assertJsonPath('preferences', $preferences);
        $this->assertDatabaseCount('spirit_tree_preferences', 1);
        $this->travelTo($cutoff);
        $this->getJson(self::AWAY)->assertOk()->assertJsonCount(4, 'preferences')
            ->assertJsonPath('preferences.0.ends_at', $cutoff->copy()->addDays(5)->toIso8601String());
        $this->assertDatabaseCount('spirit_tree_preferences', 2);
    }

    public function test_changed_price_requires_a_new_confirmation_but_does_not_invalidate_a_receipt(): void
    {
        // 同一取引の再送は旧単価で応答し、別取引に古い単価を送った場合だけ拒否する。
        WarehouseStock::change(1, $this->rice, 3);
        $receipt = $this->offer(2);
        $this->postJson(self::OFFER, $receipt)->assertOk()->assertJsonPath('total_exp', 20);
        config(['village.offering.exp.normal' => 12]);
        $this->postJson(self::OFFER, $receipt)->assertOk()->assertJsonPath('total_exp', 20);
        $oldQuote = $this->offer();
        $this->postJson(self::OFFER, $oldQuote)->assertConflict();
        $oldQuote['items'][0]['unit_exp'] = 12;
        $this->postJson(self::OFFER, $oldQuote)->assertOk()->assertJsonPath('total_exp', 12);
        $this->assertDatabaseHas('villages', ['id' => 1, 'exp' => 32]);
        $this->assertSame(0, $this->withoutBlessings(1));
    }

    private function withoutBlessings(int $owner): int
    {
        return WarehouseStock::used($owner) - DB::table('user_blessings')->where('user_id', $owner)->sum('total');
    }
}

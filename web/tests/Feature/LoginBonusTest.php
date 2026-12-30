<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class LoginBonusTest extends TestCase
{
    private const API = '/api/world/login-bonus';
    private const CLAIM = self::API.'/claim';
    private const MIGRATION = 'migrations/2026_12_15_100000_add_login_bonus_choices.php';
    private const SETTINGS = '/settings/login-bonuses';

    protected function setUp(): void
    {
        parent::setUp();
        // 独自にテーブルを作成・削除するので、メモリ内のSQLite以外では進めない。
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->withoutVite();
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('text_id')->nullable();
            $table->softDeletes();
        });
        DB::table('users')->insert([['id' => 1, 'name' => '村人'], ['id' => 2, 'name' => '村民']]);
        // 管理画面では報酬の名前に加えて品目説明と消費効果も使う。
        foreach (['010000_create_item_categories_table', '010001_create_items_table', '010003_create_user_items_table',
            '010006_create_consumable_effects_table'] as $file) {
            (require database_path("migrations/2026_11_30_{$file}.php"))->up();
        }
        (require database_path('migrations/2026_12_01_010000_add_description_to_items.php'))->up();
        Schema::table('consumable_effects', fn (Blueprint $table) => $table->unsignedInteger('duration_seconds')->nullable());
        Schema::table('items', function (Blueprint $table) {
            // 専用画像の未制作を表す村独自品も報酬候補に含める。
            $table->string('rarity')->default('normal');
            $table->boolean('is_village_collectible')->default(false);
        });
        DB::table('item_categories')->insert(['id' => 1, 'code' => 'consumable', 'name' => '消耗品']);
        foreach (['twin_harvest_bell', 'golden_harvest_bells', 'midnight_harvest_bells', 'fruit', 'honey', 'leaf'] as $index => $code) {
            DB::table('items')->insert(['id' => $index + 1, 'code' => $code, 'category_id' => 1, 'name' => $code]);
        }
        (require database_path('migrations/2026_12_07_080000_create_login_bonus_tables.php'))->up();
        (require database_path('migrations/2026_12_08_010000_create_user_harvest_collection.php'))->up();
        (require database_path('migrations/2026_12_07_080001_register_login_bonus_rewards.php'))->up();
        (require database_path(self::MIGRATION))->up();
        config(['settings.username' => 'editor', 'settings.password' => 'test']);
    }

    // 表示した日付と候補の版をそのまま送る。報酬の数量や通算日数はクライアントで決めない。
    private function selection(array $offer, array $ids): array
    {
        return ['date' => $offer['date'], 'offer_token' => $offer['offer_token'], 'item_ids' => $ids];
    }

    private function settings(int $day, int $count, array $ids, int $quantity = 1): array
    {
        return [
            'day' => $day, 'select_count' => $count,
            'items' => array_map(fn ($id) => ['item_id' => $id, 'quantity' => $quantity], $ids),
        ];
    }

    public function test_tokyo_midnight_repeat_and_missed_day(): void
    {
        $this->postJson(self::API)->assertUnauthorized();
        $this->postJson(self::CLAIM)->assertUnauthorized();
        $this->actingAs(User::findOrFail(1));
        $this->travelTo(CarbonImmutable::parse('2026-12-07T14:59:59Z'));
        DB::table('user_items')->insert(['user_id' => 1, 'item_id' => 1, 'quantity' => 200]);

        // トップとワールドの両方を開いてもログインは1日分。候補が1種類でもOKを押すまでは付与しない。
        $offer = $this->postJson(self::API, ['user_id' => 2, 'day' => 30])->assertOk()
            ->assertJsonPath('date', '2026-12-07')->assertJsonPath('day', 1)->assertJsonPath('received', false)
            ->assertJsonPath('select_count', 1)->assertJsonPath('items.0.id', 1)->assertJsonPath('rewards', [])->json();
        $this->postJson(self::API)->assertOk()->assertJsonPath('day', 1)->assertJsonPath('received', false);
        $this->assertDatabaseCount('login_bonus_visits', 1);
        $this->assertDatabaseCount('login_bonus_claims', 0);
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'quantity' => 200]);

        $request = $this->selection($offer, [1]);
        $this->postJson(self::CLAIM, $request + ['user_id' => 2, 'day' => 30, 'quantity' => 999])
            ->assertOk()->assertJsonPath('received', true)->assertJsonPath('offer_token', null)
            ->assertJsonPath('day', 1)->assertJsonPath('rewards.0.quantity', 1);
        $this->postJson(self::CLAIM, $request)->assertOk()->assertJsonCount(1, 'rewards');
        $this->assertDatabaseCount('login_bonus_claims', 1);
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'quantity' => 201]);

        // 2日目は受取前に閉じ、翌日はログインしない。次の訪問は3日目で、2日目を遡って受け取れない。
        $this->travelTo(CarbonImmutable::parse('2026-12-07T15:00:00Z'));
        $second = $this->postJson(self::API)->assertOk()->assertJsonPath('date', '2026-12-08')
            ->assertJsonPath('day', 2)->assertJsonPath('received', false)->json();
        $this->travelTo(CarbonImmutable::parse('2026-12-09T15:00:00Z'));
        $this->postJson(self::CLAIM, $this->selection($second, [1]))->assertConflict();
        $this->postJson(self::API)->assertOk()->assertJsonPath('date', '2026-12-10')->assertJsonPath('day', 3)
            ->assertJsonPath('calendar.0.received', true)->assertJsonPath('calendar.1.received', false)
            ->assertJsonPath('calendar.1.items', [])->assertJsonPath('calendar.1.select_count', 0)
            ->assertJsonCount(100, 'calendar')->assertJsonCount(3, 'calendar.29.items')->assertJsonPath('calendar.30.items.0.id', 1);
        $this->postJson(self::CLAIM, $this->selection($second, [1]))->assertConflict();
        $this->assertDatabaseCount('login_bonus_visits', 3);
        $this->assertDatabaseCount('login_bonus_claims', 1);
        $this->assertDatabaseMissing('login_bonus_visits', ['user_id' => 2]);
        $this->assertDatabaseMissing('login_bonus_claims', ['user_id' => 2]);
    }

    public function test_daily_choices_grant_only_the_selected_items_and_their_configured_quantities(): void
    {
        // 候補数・選択数・品目ごとの付与個数を独立して設定する。
        $this->withBasicAuth('editor', 'test');
        $this->put(self::SETTINGS, $this->settings(1, 1, [1, 2, 3]))->assertRedirect();
        $this->put(self::SETTINGS, $this->settings(5, 2, [1, 2, 3], 2))->assertRedirect();
        $tenth = $this->settings(10, 3, [1, 2, 3, 4, 5]);
        $tenth['items'][4]['quantity'] = 7;
        $this->put(self::SETTINGS, $tenth)->assertRedirect();

        $this->actingAs(User::findOrFail(1));
        $start = CarbonImmutable::parse('2026-12-01 12:00', 'Asia/Tokyo');
        $choices = [1 => [2], 5 => [1, 3], 10 => [5, 3, 1]];
        for ($day = 1; $day <= 10; $day++) {
            $this->travelTo($start->addDays($day - 1));
            $offer = $this->postJson(self::API)->assertOk()->assertJsonPath('day', $day)->json();
            if (!isset($choices[$day])) {
                continue;
            }
            $ids = $choices[$day];
            $this->assertCount($day === 10 ? 5 : 3, $offer['items']);
            $this->assertSame(count($ids), $offer['select_count']);
            $this->assertSame(count($ids), $offer['calendar'][$day - 1]['select_count']);
            $claimed = $this->postJson(self::CLAIM, $this->selection($offer, $ids))->assertOk()->json();
            $this->assertEqualsCanonicalizing($ids, array_column($claimed['rewards'], 'id'));
            $this->assertEqualsCanonicalizing($ids, array_column($claimed['calendar'][$day - 1]['items'], 'id'));
            if ($day === 1) {
                // 別タブが別の品目で確定しても、最初に届いた明細だけを返す。
                $this->postJson(self::CLAIM, $this->selection($offer, [1]))->assertOk()->assertJsonPath('rewards.0.id', 2);
            }
        }
        $this->assertDatabaseCount('login_bonus_claims', 3);
        $this->assertDatabaseCount('user_items', 4);
        foreach ([1 => 3, 2 => 1, 3 => 3, 5 => 7] as $id => $quantity) {
            $this->assertDatabaseHas('user_items', ['user_id' => 1, 'item_id' => $id, 'quantity' => $quantity]);
        }
        $this->assertDatabaseMissing('user_harvest_collection', ['user_id' => 1, 'item_id' => 4]);
    }

    public function test_today_previews_effects_per_item_without_changing_the_calendar_or_claim_history(): void
    {
        // 同じ日に鈴・花蜜・大鷲・効果のない素材が並んでも、選択前にそれぞれの説明が届く。
        DB::table('item_categories')->insert(['id' => 2, 'code' => 'other', 'name' => 'その他']);
        DB::table('items')->insert([
            ['id' => 7, 'category_id' => 1, 'code' => 'basket_eagle', 'name' => '籠持ちの大鷲', 'description' => null],
            ['id' => 8, 'category_id' => 2, 'code' => 'stone', 'name' => '石', 'description' => '製作に使う石。'],
        ]);
        DB::table('consumable_effects')->insert([
            ['item_id' => 1, 'effect_code' => 'additional_harvest_draws', 'value' => 1],
            ['item_id' => 5, 'effect_code' => 'expedition_exp_percent', 'value' => 150],
        ]);
        $this->withBasicAuth('editor', 'test')->put(self::SETTINGS, $this->settings(1, 2, [1, 5, 7, 8], 3))->assertRedirect();
        $this->actingAs(User::findOrFail(1));
        $offer = $this->postJson(self::API)->assertOk()
            ->assertJsonPath('items.0.effects.0', '遠征に参加する全員の通常抽選 +1回')
            ->assertJsonPath('items.1.effects.0', '遠征に参加する全員の獲得経験値が通常の150%に')
            ->assertJsonPath('items.2.effects.0', '駐屯中の妖精1体のバッグの中身をすべて倉庫へ転送')
            ->assertJsonPath('items.3.effects', [])->assertJsonPath('items.3.description', '製作に使う石。')
            ->assertJsonMissingPath('calendar.0.items.0.effects')->assertJsonMissingPath('tomorrow.0.effects')->json();
        $this->assertDatabaseCount('user_items', 0);

        // 表示専用の説明を更新しても選択は有効で、付与数量や受領済み明細には影響しない。
        DB::table('items')->where('id', 8)->update(['description' => '新しい説明']);
        $this->postJson(self::CLAIM, $this->selection($offer, [1, 8]))->assertOk()
            ->assertJsonPath('rewards.0.quantity', 3)->assertJsonMissingPath('rewards.0.effects')
            ->assertJsonMissingPath('rewards.1.description');
        $this->postJson(self::API)->assertOk()->assertJsonPath('received', true)->assertJsonMissingPath('items.0.effects');
    }

    public function test_invalid_or_stale_selections_never_grant_rewards(): void
    {
        $this->withBasicAuth('editor', 'test')->put(self::SETTINGS, $this->settings(1, 2, [1, 2, 3]))->assertRedirect();
        $this->actingAs(User::findOrFail(1));
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00', 'Asia/Tokyo'));
        $this->postJson(self::CLAIM, ['date' => '2026-12-07', 'offer_token' => str_repeat('a', 64),
            'item_ids' => [1, 2]])->assertConflict();
        $this->assertDatabaseCount('login_bonus_visits', 0);
        $offer = $this->postJson(self::API)->assertOk()->json();
        $this->postJson(self::CLAIM, [])->assertUnprocessable();
        foreach ([[], [1], [1, 2, 3], [1, 1], [1, 6], [1, '2'], [1, true], ['a' => 1, 'b' => 2]] as $ids) {
            $this->postJson(self::CLAIM, $this->selection($offer, $ids))->assertUnprocessable();
        }

        // 候補IDが同じでも、表示後に数量が変わった場合は取り直す。
        $this->put(self::SETTINGS, $this->settings(1, 2, [1, 2, 3], 9))->assertRedirect();
        $this->postJson(self::CLAIM, $this->selection($offer, [1, 2]))->assertConflict();
        $this->assertDatabaseCount('login_bonus_claims', 0);
        $this->assertDatabaseCount('user_items', 0);
        $this->assertDatabaseCount('user_harvest_collection', 0);
        $fresh = $this->postJson(self::API)->assertOk()->json();
        $this->postJson(self::CLAIM, $this->selection($fresh, [1, 2]))->assertOk()->assertJsonPath('rewards.0.quantity', 9);
    }

    public function test_full_reward_schedule_and_default_after_day_thirty(): void
    {
        $this->actingAs(User::findOrFail(1));
        $start = CarbonImmutable::parse('2026-12-01 12:00:00', 'Asia/Tokyo');
        for ($day = 1; $day <= 32; $day++) {
            $this->travelTo($start->addDays($day - 1));
            $offer = $this->postJson(self::API)->assertOk()->json();
            $expected = match ($day) {
                5, 10, 26, 27, 28, 29 => [2],
                15 => [3],
                30 => [1, 2, 3],
                default => [1],
            };
            $this->assertSame($day, $offer['day']);
            $this->assertSame(count($expected), $offer['select_count']);
            $receipt = $this->postJson(self::CLAIM, $this->selection($offer, $expected))->assertOk()->json();
            $this->assertSame($expected, array_column($receipt['rewards'], 'id'), "Day $day");
            $this->assertSame(array_fill(0, count($expected), 1), array_column($receipt['rewards'], 'quantity'));
            if ($day === 29) {
                $this->assertSame([1, 2, 3], array_column($receipt['tomorrow'], 'id'));
            }
        }
        $this->assertDatabaseCount('login_bonus_claims', 32);
    }

    public function test_admin_picker_previews_actual_effects_and_includes_non_shop_items(): void
    {
        // 報酬1個あたりの効果量・適用範囲・期限を、商品としての販売有無にかかわらず確認できる。
        DB::table('item_categories')->insert(['id' => 2, 'code' => 'other', 'name' => 'その他']);
        // 専用画像のある非売品と、共通画像を使う村独自品を同じ一覧で確認する。
        DB::table('items')->insert(['id' => 7, 'category_id' => 2, 'code' => 'umeda_plum_amber', 'name' => '梅花の琥珀飾り',
            'description' => '一輪の梅を琥珀に閉じ込め、紅の房を添えた飾り。', 'unit_weight' => 10, 'is_village_collectible' => true]);
        DB::table('items')->insert(['id' => 8, 'category_id' => 2, 'code' => 'test_village_token', 'name' => '村の記念品',
            'is_village_collectible' => true]);
        DB::table('consumable_effects')->insert([
            ['item_id' => 2, 'effect_code' => 'additional_harvest_draws', 'value' => 2, 'duration_seconds' => null],
            ['item_id' => 4, 'effect_code' => 'warehouse_capacity', 'value' => 5, 'duration_seconds' => 90000],
            ['item_id' => 5, 'effect_code' => 'expedition_exp_percent', 'value' => 150, 'duration_seconds' => null],
            ['item_id' => 6, 'effect_code' => 'warehouse_capacity', 'value' => 10, 'duration_seconds' => null],
        ]);

        $page = $this->withBasicAuth('editor', 'test')->get(self::SETTINGS.'?day=1')
            ->assertOk()->assertSee('id="item-picker"', false)->assertSee('id="item-search"', false);
        $items = collect($page->viewData('items'))->keyBy('code');
        $this->assertCount(8, $items);
        $this->assertStringEndsWith('/assets/images/items/shared/village-unique.svg', $items['test_village_token']['image']);
        $this->assertSame('その他', $items['umeda_plum_amber']['category_name']);
        $this->assertSame('一輪の梅を琥珀に閉じ込め、紅の房を添えた飾り。', $items['umeda_plum_amber']['description']);
        $this->assertSame(10, $items['umeda_plum_amber']['unit_weight']);
        $this->assertSame([], $items['umeda_plum_amber']['effects']);
        $this->assertStringEndsWith('/assets/images/items/other/umeda_plum_amber.webp', $items['umeda_plum_amber']['image']);
        $this->assertStringContainsString('全員の通常抽選 +2回', $items['golden_harvest_bells']['effects'][0]);
        $this->assertStringContainsString('通常の150%', $items['honey']['effects'][0]);
        $this->assertStringContainsString('+5個（1日1時間）', $items['fruit']['effects'][0]);
        $this->assertStringContainsString('+10個（永久）', $items['leaf']['effects'][0]);
    }

    public function test_admin_picker_lists_harvest_terrain_and_separates_weapon_bonus_by_specialty(): void
    {
        // 地形と装備は報酬選択に必要な関連マスタのみ追加し、本来のリレーションから取得する。
        foreach (['2026_09_09_233543_create_terrains_table', '2026_11_30_010002_create_terrain_harvest_items_table',
            '2026_11_30_010007_create_equipment_sets_table', '2026_11_30_010008_create_equipment_definitions_table',
            '2026_11_30_010010_create_equipment_effects_table', '2026_12_05_050000_create_weapon_and_crafting_tables'] as $file) {
            (require database_path("migrations/{$file}.php"))->up();
        }
        DB::table('item_categories')->insert([
            ['id' => 2, 'code' => 'harvest', 'name' => '収穫品'],
            ['id' => 3, 'code' => 'equipment', 'name' => '装備品'],
        ]);
        DB::table('items')->insert([
            ['id' => 7, 'code' => 'hare_fur', 'name' => 'ノウサギの毛束', 'category_id' => 2, 'rarity' => 'rare'],
            ['id' => 8, 'code' => 'twig_bow', 'name' => '若枝の弓', 'category_id' => 3, 'rarity' => 'normal'],
        ]);
        DB::table('terrains')->insert(['code' => 'plains', 'name' => '平地']);
        DB::table('terrain_harvest_items')->insert(['item_id' => 7, 'terrain_code' => 'plains', 'specialty' => 1, 'rarity' => 'rare']);
        DB::table('weapon_types')->insert(['code' => 'bow', 'name' => '弓', 'bonus_specialty' => 1]);
        DB::table('equipment_definitions')->insert(['item_id' => 8, 'slot_code' => 'weapon', 'weapon_type_code' => 'bow']);
        DB::table('equipment_effects')->insert(['item_id' => 8, 'stat_code' => 'bag_capacity', 'operation' => 'add', 'value' => 10]);
        DB::table('weapon_type_effects')->insert(['weapon_type_code' => 'bow', 'stat_code' => 'hunting_normal_quantity', 'operation' => 'add', 'value' => 1]);

        $page = $this->withBasicAuth('editor', 'test')->get(self::SETTINGS.'?day=1')->assertOk();
        $items = collect($page->viewData('items'))->keyBy('code');
        $this->assertSame('rare', $items['hare_fur']['rarity']);
        $this->assertStringContainsString('平地', $items['hare_fur']['effects'][0]);
        $this->assertStringContainsString('カバンの重量上限 +10', $items['twig_bow']['effects'][0]);
        $this->assertStringContainsString('狩猟系の追加効果　狩猟ノーマルの獲得数 +1', $items['twig_bow']['effects'][1]);
    }

    public function test_admin_cannot_save_invalid_choices_or_delete_the_default(): void
    {
        $this->get(self::SETTINGS)->assertUnauthorized();
        $this->putJson(self::SETTINGS, $this->settings(1, 1, [2]))->assertUnauthorized();
        $this->withBasicAuth('editor', 'test');
        foreach ([
            $this->settings(1, 1, []),
            $this->settings(1, 1, [1, 2, 3, 4, 5, 6]),
            $this->settings(1, 1, [2, 2]),
            $this->settings(1, 1, [2], 0),
            $this->settings(1, 0, [1, 2]),
            $this->settings(1, 3, [1, 2]),
            $this->settings(1, 4, [1, 2, 3, 4]),
            ['day' => 1, 'items' => [['item_id' => 2, 'quantity' => 1]]],
        ] as $input) {
            $this->putJson(self::SETTINGS, $input)->assertUnprocessable();
        }
        $this->deleteJson(self::SETTINGS, ['day' => 0])->assertUnprocessable();
        $this->assertDatabaseHas('login_bonus_days', ['streak_day' => 1, 'select_count' => 1]);
        $this->assertDatabaseHas('login_bonus_rewards', ['streak_day' => 1, 'item_id' => 1, 'quantity' => 1]);
    }

    public function test_admin_can_edit_milestones_and_default_without_changing_received_items(): void
    {
        $this->withBasicAuth('editor', 'test')->get(self::SETTINGS.'?day=100')->assertOk()->assertSee('select_count');
        $this->put(self::SETTINGS, $this->settings(0, 1, [2, 3], 4))->assertRedirect();
        $this->put(self::SETTINGS, $this->settings(100, 2, [1, 2, 3], 3))->assertRedirect();

        // 通算100日目は51〜100日目の最終マス。間隔が空いても101日目から新しいページを開く。
        $today = CarbonImmutable::parse('2026-12-07 08:00', 'Asia/Tokyo');
        $this->travelTo($today);
        $this->actingAs(User::findOrFail(1));
        $visits = [];
        foreach (range(1, 99) as $day) {
            $visits[] = ['user_id' => 1, 'login_date' => $today->subDays(100 - $day)->toDateString(), 'day' => $day];
        }
        DB::table('login_bonus_visits')->insert($visits);
        $offer = $this->postJson(self::API)->assertOk()->assertJsonPath('day', 100)->assertJsonCount(3, 'items')
            ->assertJsonPath('tomorrow.0.id', 2)->assertJsonPath('tomorrow.0.quantity', 4)->json();
        $this->postJson(self::CLAIM, $this->selection($offer, [1, 3]))->assertOk();
        $this->delete(self::SETTINGS, ['day' => 100])->assertRedirect();
        $this->assertDatabaseMissing('login_bonus_days', ['streak_day' => 100]);
        $this->assertDatabaseMissing('login_bonus_rewards', ['streak_day' => 100]);
        $this->postJson(self::API)->assertOk()->assertJsonCount(2, 'rewards')
            ->assertJsonPath('calendar.0.day', 51)->assertJsonPath('calendar.49.received', true)
            ->assertJsonPath('calendar.49.items.0.quantity', 3)->assertJsonPath('calendar.50.items.0.quantity', 4);
        $this->travel(3)->days();
        $next = $this->postJson(self::API)->assertOk()->assertJsonPath('day', 101)
            ->assertJsonPath('calendar.0.day', 101)->assertJsonCount(2, 'items')->assertJsonPath('select_count', 1)->json();
        $this->postJson(self::CLAIM, $this->selection($next, [2]))->assertOk();
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'item_id' => 1, 'quantity' => 3]);
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'item_id' => 2, 'quantity' => 4]);
    }

    public function test_legacy_claims_count_once_per_user_in_date_order_across_streak_resets(): void
    {
        // 旧方式の連続日数が再度1になった履歴も、他のユーザーと混ぜずログイン日順に数える。
        $migration = require database_path(self::MIGRATION);
        $migration->down();
        foreach ([[1, '2026-12-07', 3], [2, '2026-12-03', 2], [1, '2026-12-01', 1]] as [$owner, $date, $item]) {
            DB::table('login_bonus_claims')->insert([
                'user_id' => $owner, 'login_date' => $date, 'streak_day' => 1, 'granted_at' => $date.' 00:00:00',
                'rewards' => json_encode([['id' => $item, 'quantity' => 2]], JSON_THROW_ON_ERROR),
            ]);
        }
        $migration->up();
        $this->assertDatabaseCount('login_bonus_visits', 3);
        $this->assertDatabaseHas('login_bonus_visits', ['user_id' => 2, 'day' => 1]);
        $this->assertDatabaseHas('login_bonus_claims', ['user_id' => 1, 'login_date' => '2026-12-07', 'streak_day' => 1]);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 12:00', 'Asia/Tokyo'));
        $this->actingAs(User::findOrFail(1));
        $this->postJson(self::API)->assertOk()->assertJsonPath('day', 2)->assertJsonPath('received', true)
            ->assertJsonPath('calendar.0.items.0.id', 1)->assertJsonPath('calendar.1.items.0.id', 3);
        $this->assertDatabaseCount('user_items', 0);
    }

    public function test_legacy_oversized_offer_can_be_fixed_before_claiming(): void
    {
        // 旧画面で6品以上登録されていた場合は、自動で品目を落としたり全品付与したりしない。
        $migration = require database_path(self::MIGRATION);
        $migration->down();
        foreach (range(2, 6) as $id) {
            DB::table('login_bonus_rewards')->insert(['streak_day' => 1, 'item_id' => $id, 'quantity' => 1]);
        }
        $migration->up();
        $this->assertDatabaseHas('login_bonus_days', ['streak_day' => 1, 'select_count' => 3]);
        $this->actingAs(User::findOrFail(1));
        $this->postJson(self::API)->assertServiceUnavailable();
        $this->assertDatabaseCount('login_bonus_claims', 0);
        $this->assertDatabaseCount('user_items', 0);
        $this->withBasicAuth('editor', 'test')->put(self::SETTINGS, $this->settings(1, 3, [1, 2, 3, 4, 5]))->assertRedirect();
        $this->postJson(self::API)->assertOk()->assertJsonPath('day', 1)->assertJsonCount(5, 'items');
    }

    public function test_failed_receipt_rolls_back_stock_and_can_be_retried(): void
    {
        $this->actingAs(User::findOrFail(1));
        $this->travelTo(CarbonImmutable::parse('2026-12-07 12:00', 'Asia/Tokyo'));
        $offer = $this->postJson(self::API)->assertOk()->json();
        $request = $this->selection($offer, [1]);
        DB::statement("CREATE TRIGGER refuse_receipt BEFORE INSERT ON login_bonus_claims BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->postJson(self::CLAIM, $request)->assertInternalServerError();
        $this->assertDatabaseCount('user_items', 0);
        $this->assertDatabaseCount('user_harvest_collection', 0);
        $this->assertDatabaseCount('login_bonus_visits', 1);
        DB::statement('DROP TRIGGER refuse_receipt');
        $this->postJson(self::CLAIM, $request)->assertOk()->assertJsonPath('day', 1);
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'quantity' => 1]);
    }
}

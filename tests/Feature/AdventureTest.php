<?php

namespace Tests\Feature;

use App\Models\Character;
use App\Models\Item;
use App\Models\User;
use App\Services\ExpeditionClock;
use App\Services\WeaponEffects;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\WorldFixture;
use Tests\TestCase;

final class AdventureTest extends TestCase
{
    use WorldFixture { setUp as world; }

    protected function setUp(): void
    {
        // 本番や並列試験用の接続では実行しない。
        if (getenv('EXPEDITION_TEST_SOCKET')) {
            $this->markTestSkipped();
        }
        $this->world();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->withoutVite();
        config(['settings.username' => 'operator', 'settings.password' => 'fixture']);
        Schema::table('users', fn (Blueprint $t) => $t->string('text_id')->nullable());
        foreach (['2026_12_19_010000_create_spirit_tree_events', '2026_12_20_050000_create_operations_and_rewards',
            '2026_12_20_060000_seed_spirit_recipes', '2026_12_05_020000_create_shop_transactions',
            // ガチャ導入時の有料残高列を含む取引台帳で照会する。
            '2026_12_07_090000_create_shop_gachas', '2026_12_20_030000_add_shop_settlement'] as $file) {
            (require database_path("migrations/$file.php"))->up();
        }
    }

    public function test_chests_move_independently_and_invalid_candidates_do_not_replace_them(): void
    {
        $url = '/settings/treasures';
        $input = ['cells' => ['home', 'away'], 'enabled' => 1, 'item_id' => Item::where('code', 'rice')->value('id'), 'quantity' => 2];
        $this->postJson($url, $input)->assertUnauthorized();
        $this->withBasicAuth('operator', 'fixture');
        foreach (['A', 'B'] as $name) {
            $this->post($url, $input + compact('name'))->assertRedirect();
        }
        $this->get($url.'?edit=1')->assertOk()->assertSee('地図から候補');
        $this->postJson($url.'/1', ['name' => 'A', 'cells' => ['home', 'home']] + $input)->assertUnprocessable();
        DB::table('treasure_chests')->where('id', 1)->update(['village_id' => 1]);
        DB::table('treasure_chests')->where('id', 2)->update(['village_id' => 2]);
        $this->postJson('/api/villages/home/expeditions', ['reference' => (string) Str::uuid(), 'character_id' => 1, 'mode' => 'solo', 'supplies' => []])->assertOk();
        $this->travel(10)->minutes();
        for ($i = 0; $i < 5; $i++) {
            app(ExpeditionClock::class)->settle();
        }
        $this->assertDatabaseHas('treasure_chests', ['id' => 1, 'village_id' => 2, 'generation' => 2]);
        $this->assertDatabaseHas('treasure_chests', ['id' => 2, 'village_id' => 2, 'generation' => 1]);
        $this->assertDatabaseCount('treasure_finds', 1);
        $this->assertSame('A', collect(json_decode(DB::table('harvest_expedition_members')->value('rewards'), true))->last()['treasure']);
    }

    public function test_guide_counts_actual_progress_and_resets_only_daily_rewards_at_midnight(): void
    {
        $claim = '/api/adventure/claim';
        $this->postJson($claim, ['key' => 'tutorial'])->assertConflict();
        $this->postJson('/api/villages/home/expeditions', ['reference' => (string) Str::uuid(), 'character_id' => 1, 'mode' => 'solo', 'supplies' => []])->assertOk();
        $this->travel(10)->minutes();
        for ($i = 0; $i < 5; $i++) {
            app(ExpeditionClock::class)->settle();
        }
        DB::table('spirit_tree_events')->insert(['village_id' => 1, 'user_id' => 1, 'kind' => 'offering', 'importance' => 1, 'before_level' => 1, 'after_level' => 1, 'created_at' => now()]);
        $state = $this->getJson('/api/adventure')->assertOk()->assertJsonPath('rewards.0.ready', true)->json();
        foreach ($state['rewards'] as $r) {
            $this->postJson($claim, ['key' => $r['key']])->assertNoContent();
            $this->postJson($claim, ['key' => $r['key']])->assertNoContent();
        }
        $this->assertDatabaseCount('player_reward_claims', 3);
        $this->travelTo(now()->addDay()->startOfDay());
        $this->getJson('/api/adventure')->assertJsonPath('rewards.0.claimed', true)->assertJsonPath('rewards.1.ready', false)->assertJsonPath('rewards.2.ready', false);
    }

    public function test_forge_converts_boss_materials_and_reuses_existing_receipt(): void
    {
        $material = Item::where('code', 'boss_tomori_7')->value('id');
        DB::table('user_items')->insert(['user_id' => 1, 'item_id' => $material, 'quantity' => 3]);
        $this->getJson('/api/adventure')->assertOk()->assertJsonCount(12, 'recipes');
        foreach (['boss_tomori_7', 'boss_tomori_7', 'boss_tomori_7', 'twig_bow'] as $code) {
            $recipe = DB::table('craft_recipes')->where('code', 'spirit_'.$code)->value('id');
            $payload = ['recipe_id' => $recipe, 'reference' => (string) Str::uuid(), 'expected_cost' => $code === 'twig_bow' ? 3 : 1];
            // 表示と異なる必要数で在庫が消費されないこと。
            $this->postJson('/api/workshop/crafts', ['expected_cost' => 2] + $payload)->assertConflict();
            $this->postJson('/api/workshop/crafts', $payload)->assertNoContent();
            $this->postJson('/api/workshop/crafts', $payload)->assertNoContent();
        }
        $this->assertDatabaseCount('craft_receipts', 4);
        $this->assertDatabaseHas('equipment_instances', ['user_id' => 1, 'item_id' => Item::where('code', 'twig_bow')->value('id')]);
        $this->postJson('/api/workshop/crafts', ['reference' => (string) Str::uuid()] + $payload)->assertConflict();
    }

    public function test_set_effects_require_distinct_slots(): void
    {
        // 既存のテスト用装備にはセット効果表がないため、本体の定義を読み込む。
        (require database_path('migrations/2026_11_30_010011_create_equipment_set_effects_table.php'))->up();
        $set = DB::table('equipment_sets')->insertGetId(['code' => 'test', 'name' => '双葉']);
        $pieces = Item::whereIn('code', ['twig_bow', 'amber_sword'])->get();
        DB::table('equipment_definitions')->whereIn('item_id', $pieces->pluck('id'))->update(['set_id' => $set]);
        DB::table('equipment_set_effects')->insert(['set_id' => $set, 'required_pieces' => 2, 'stat_code' => 'boss_hp_pct', 'value' => 15, 'operation' => 'add']);
        $fairy = Character::firstOrFail();
        $this->assertCount(0, WeaponEffects::active($fairy, $pieces)->where('stat_code', 'boss_hp_pct'));
        $pieces->last()->equipmentDefinition->slot_code = 'head';
        $this->assertCount(1, WeaponEffects::active($fairy, $pieces)->where('stat_code', 'boss_hp_pct'));
    }

    public function test_sales_exclude_test_and_pending_orders_but_support_can_trace_them(): void
    {
        // 集計では本番入金だけ、照会ではテスト・未入金も注文番号で検索できる。
        $this->withBasicAuth('operator', 'fixture');
        foreach ([[1, 'completed', 160], [0, 'completed', 480], [1, 'pending', 800]] as $i => [$live,$status,$yen]) {
            DB::table('shop_orders')->insert(['user_id' => 1, 'reference' => (string) Str::uuid(), 'kind' => 'topup', 'provider' => 'stripe',
                'product_code' => 'test', 'quantity' => 1, 'status' => $status, 'stripe_live' => $live, 'provider_reference' => 'cs_case_'.$i,
                'product_name' => '試験プラン'.$i, 'amount_jpy' => $yen, 'created_at' => now(), 'completed_at' => $status === 'completed' ? now() : null]);
        }
        $this->get('/settings/sales')->assertOk()->assertSee('160円')->assertDontSee('480円')->assertDontSee('800円');
        $this->get('/settings/purchases?q=cs_case_2')->assertOk()->assertSee('試験プラン2')->assertDontSee('試験プラン0');
        $this->get('/settings/ledger?user=1')->assertOk()->assertSee('試験プラン0')->assertSee('試験プラン1');
    }

    public function test_support_gifts_admin_auth_and_pages(): void
    {
        $this->get('/contact')->assertOk();
        $this->get('/faq')->assertOk();
        $this->post('/contact', ['body' => '未付与', 'category' => 'payment', 'email' => 'a@example.test'])->assertSessionHas('ticket');
        $pages = ['operations', 'purchases', 'sales', 'ledger', 'support', 'gifts', 'forge', 'treasures', 'users/1'];
        foreach ($pages as $p) {
            $this->get('/settings/'.$p)->assertUnauthorized();
        }
        $this->withBasicAuth('operator', 'fixture');
        foreach ($pages as $p) {
            $this->get('/settings/'.$p)->assertOk();
        }
        $this->patch('/settings/support/1', ['status' => 'closed'])->assertRedirect();
        $this->assertDatabaseHas('support_requests', ['status' => 'closed']);
        $payload = ['reference' => (string) Str::uuid(), 'audience' => 'one', 'title' => 'プレゼント', 'item_id' => Item::first()->id, 'quantity' => 2, 'user_id' => 1];
        $this->postJson('/settings/gifts', ['audience' => 'all'] + $payload)->assertUnprocessable();
        $this->post('/settings/gifts', $payload)->assertRedirect();
        $this->post('/settings/gifts', $payload)->assertRedirect();
        $this->assertDatabaseCount('operator_gifts', 1);
        $key = $payload['reference'];
        $this->actingAs(User::findOrFail(2))->postJson('/api/adventure/claim', compact('key'))->assertConflict();
        $this->actingAs(User::findOrFail(1))->postJson('/api/adventure/claim', compact('key'))->assertNoContent();
        $this->postJson('/api/adventure/claim', compact('key'))->assertNoContent();
        $this->assertDatabaseCount('player_reward_claims', 1);
        // 全員配布後に作成されたアカウントには、以前の配布を引き継がない。
        $global = (string) Str::uuid();
        $this->post('/settings/gifts', ['reference' => $global, 'audience' => 'all', 'confirm_all' => 1] + $payload)->assertRedirect();
        DB::table('users')->insert(['name' => '新規', 'id' => 3, 'village_id' => 1]);
        $this->actingAs(User::findOrFail(3))->postJson('/api/adventure/claim',['key' => $global])->assertConflict();
        $this->actingAs(User::findOrFail(2))->postJson('/api/adventure/claim',['key' => $global])->assertNoContent();
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CharacterHarvestTest extends TestCase
{
    private const URL = '/api/characters/1/harvest';

    protected function setUp(): void
    {
        parent::setUp();
        // 独立したSQLite上で、抽選・在庫・限定品・受取記録を実際のDB取引で検証する。
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->unsignedBigInteger('village_id'); $t->softDeletes();
        });
        Schema::create('terrains', function (Blueprint $t) {
            $t->string('code')->primary(); $t->string('name');
        });
        Schema::create('villages', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('terrain_code');
        });
        Schema::create('characters', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('village_id');
            $t->unsignedInteger('level')->default(1); $t->unsignedInteger('specialty')->default(1);
            $t->unsignedBigInteger('destination_village_id')->nullable(); $t->json('travel_path')->nullable();
            $t->timestamp('departed_at')->nullable(); $t->timestamp('arrives_at')->nullable(); $t->timestamps();
            $t->dateTime('stationed_at')->nullable();
        });
        Schema::create('terrain_harvest_items', function (Blueprint $t) {
            $t->id(); $t->string('terrain_code'); $t->integer('specialty')->nullable();
            $t->string('rarity'); $t->unsignedBigInteger('item_id');
        });
        foreach (['2026_11_30_010000', '2026_11_30_010001', '2026_11_30_010003', '2026_11_30_010004',
            '2026_11_30_010005', '2026_11_30_010006', '2026_11_30_010007', '2026_11_30_010008',
            '2026_11_30_010009', '2026_11_30_010010', '2026_12_01_010000', '2026_12_02_010000', '2026_12_02_010001',
            '2026_12_05_050000'] as $prefix) {
            (require glob(database_path("migrations/{$prefix}_*.php"))[0])->up();
        }
        DB::table('item_categories')->insert([['id' => 1, 'code' => 'harvest', 'name' => '収穫物'],
            ['id' => 2, 'code' => 'consumable', 'name' => '消費品'],
            ['id' => 3, 'code' => 'other', 'name' => 'その他'], ['id' => 4, 'code' => 'equipment', 'name' => '装備品']]);
        foreach (glob(database_path('migrations/2026_12_05_01000*_*.php')) as $file) {
            (require $file)->up();
        }
        foreach (['reed', 'hare_fur', 'iron_ore', 'mugwort'] as $code) {
            DB::table('items')->insert(['code' => $code, 'category_id' => 1, 'name' => $code]);
        }
        (require database_path('migrations/2026_12_05_050001_register_starter_weapons.php'))->up();
        DB::table('terrains')->insert(['code' => 'plain', 'name' => '平地']);
        DB::table('villages')->insert([['id' => 1, 'name' => '所属村', 'terrain_code' => 'plain'],
            ['id' => 2, 'name' => '旅先', 'terrain_code' => 'plain']]);
        DB::table('users')->insert([['id' => 1, 'name' => '所有者', 'village_id' => 1],
            ['id' => 2, 'name' => '別の人', 'village_id' => 1]]);
        DB::table('characters')->insert(['id' => 1, 'user_id' => 1, 'village_id' => 1]);
        $item = DB::table('items')->insertGetId(['code' => 'rice', 'category_id' => 1, 'name' => '米', 'unit_weight' => 10]);
        foreach ([1, 2, null] as $group) {
            foreach ($group ? ['normal', 'rare', 'super_rare'] : ['epic'] as $rarity) {
                DB::table('terrain_harvest_items')->insert(['terrain_code' => 'plain', 'specialty' => $group,
                    'rarity' => $rarity, 'item_id' => $item]);
            }
        }
        $this->actingAs(User::findOrFail(1));
    }

    private function item(string $code): int
    {
        return (int) DB::table('items')->where('code', $code)->value('id');
    }

    private function requestData(?string $bell, int $sequence = 1, int $village = 1): array
    {
        return ['bell_code' => $bell, 'sequence' => $sequence, 'village_id' => $village];
    }

    public static function bells(): array
    {
        return [[null, 1], ['twin_harvest_bell', 2], ['golden_harvest_bells', 3], ['midnight_harvest_bells', 4]];
    }

    public function test_crafting_consumes_warehouse_materials_atomically_and_only_once(): void
    {
        $recipe = DB::table('craft_recipes')->where('code', 'twig_bow')->value('id');
        $input = ['recipe_id' => $recipe, 'reference' => (string) \Illuminate\Support\Str::uuid()];
        DB::table('user_items')->insert(['user_id' => 1, 'item_id' => $this->item('reed'), 'quantity' => 3]);
        $this->postJson('/api/workshop/crafts', $input)->assertConflict();
        $this->assertDatabaseHas('user_items', ['item_id' => $this->item('reed'), 'quantity' => 3]);
        DB::table('user_items')->insert(['user_id' => 1, 'item_id' => $this->item('hare_fur'), 'quantity' => 1]);
        $this->postJson('/api/workshop/crafts', $input)->assertNoContent();
        $this->postJson('/api/workshop/crafts', $input)->assertNoContent();
        $this->postJson('/api/workshop/crafts', array_replace($input, ['recipe_id' => $recipe + 1]))->assertConflict();
        $this->assertDatabaseCount('craft_receipts', 1);
        $this->assertDatabaseCount('user_items', 1);
        $this->assertDatabaseHas('user_items', ['item_id' => $this->item('twig_bow'), 'quantity' => 1]);
    }

    public static function affinities(): array
    {
        return [
            ['twig_bow', 1, 'hunting_normal_quantity'], ['amber_sword', 1, 'hunting_rare_quantity'],
            ['bud_staff', 2, 'gathering_rare_quantity'], ['leaf_sickle', 2, 'gathering_normal_quantity'],
        ];
    }

    #[DataProvider('affinities')]
    public function test_each_weapon_applies_its_base_to_both_specialties_and_bonus_only_to_its_affinity(string $code, int $affinity, string $stat): void
    {
        $weapon = $this->item($code);
        DB::table('user_items')->insert(['user_id' => 1, 'item_id' => $weapon, 'quantity' => 1]);
        $url = '/api/characters/1/weapons';
        foreach ([3 - $affinity, $affinity] as $specialty) {
            DB::table('characters')->where('id', 1)->update(['specialty' => $specialty]);
            $this->getJson($url)->assertOk()->assertJsonPath('weapons.0.weapon.specialty', $affinity)->assertJsonCount(4, 'recipes');
            $change = ['previous_item_id' => null, 'item_id' => $weapon];
            $this->putJson($url, $change)->assertNoContent();
            $this->putJson($url, $change)->assertNoContent();
            $this->assertDatabaseCount('user_items', 0);
            $this->getJson(self::URL)->assertOk()->assertJsonPath('capacity', 120);
            $effects = \App\Services\WeaponEffects::active(\App\Models\Character::findOrFail(1));
            $this->assertSame($affinity === $specialty ? 2 : 1, \App\Services\WeaponEffects::count($effects, $stat, 1));
            $this->putJson($url, ['previous_item_id' => null, 'item_id' => null])->assertConflict();
            $this->putJson($url, ['previous_item_id' => $weapon, 'item_id' => null])->assertNoContent();
            $this->getJson(self::URL)->assertOk()->assertJsonPath('capacity', 110);
        }
    }

    public function test_village_weapon_drop_returns_home_and_unloads_over_capacity_before_equipping(): void
    {
        $weapon = $this->item('amber_sword');
        $change = ['previous_item_id' => null, 'item_id' => $weapon];
        $url = '/api/characters/1/weapons';
        $unload = '/api/characters/1/unload';
        DB::table('characters')->where('id', 1)->update(['village_id' => 2]);
        DB::table('village_special_drop_tables')->insert(['village_id' => 2, 'normal_rate_bps' => 10000, 'rare_rate_bps' => 0]);
        DB::table('village_special_drop_items')->insert(['village_id' => 2, 'rarity' => 'normal', 'item_id' => $weapon,
            'initial_quantity' => 1, 'remaining_quantity' => 1, 'weight' => 1]);
        $this->postJson(self::URL, $this->requestData(null, 1, 2))->assertOk()
            ->assertJsonFragment(['code' => 'amber_sword', 'name' => '琥珀の剣', 'quantity' => 1, 'village_bonus' => true]);
        $this->putJson($url, $change)->assertConflict();
        $this->postJson($unload)->assertConflict();
        $this->actingAs(User::findOrFail(2))->getJson($url)->assertNotFound();
        $this->putJson($url, $change)->assertNotFound();
        $this->postJson($unload)->assertNotFound();
        $this->actingAs(User::findOrFail(1));
        DB::table('characters')->where('id', 1)->update(['village_id' => 1, 'destination_village_id' => 2, 'arrives_at' => now()->addDay()]);
        $this->getJson($url)->assertOk()->assertJsonPath('at_home', false);
        $this->putJson($url, $change)->assertConflict();
        $this->postJson($unload)->assertConflict();
        DB::table('characters')->where('id', 1)->update(['village_id' => 2, 'destination_village_id' => 1, 'arrives_at' => now()->subSecond()]);
        DB::table('user_items')->insert(['user_id' => 1, 'item_id' => $this->item('rice'), 'quantity' => 200]);
        $this->postJson($unload)->assertNoContent();
        $this->postJson($unload)->assertNoContent();
        $this->assertDatabaseCount('character_items', 0);
        $this->assertDatabaseHas('user_items', ['item_id' => $this->item('rice'), 'quantity' => 201]);
        $this->putJson($url, $change)->assertNoContent();
        $this->assertDatabaseHas('character_equipment', ['character_id' => 1, 'item_id' => $weapon]);
        $this->putJson($url, ['previous_item_id' => $weapon, 'item_id' => $this->item('bud_staff')])->assertConflict();
        $this->putJson($url, ['previous_item_id' => $weapon, 'item_id' => $this->item('rice')])->assertUnprocessable();
        $this->assertDatabaseHas('character_equipment', ['item_id' => $weapon]);
    }

    public function test_weapon_modifies_each_matching_bell_draw_but_never_multiplies_limited_stock(): void
    {
        config(['harvest.drop_rates.epic.base' => 0,
            'harvest.drop_rates.base_weights' => ['normal' => 1, 'rare' => 0, 'super_rare' => 0]]);
        // 両系統のノーマルに同じ加算を設定し、乱数によらず鈴の4抽選を検証する。
        DB::table('weapon_type_effects')->insert(['weapon_type_code' => 'bow', 'stat_code' => 'gathering_normal_quantity',
            'operation' => 'add', 'value' => 1]);
        DB::table('character_equipment')->insert(['character_id' => 1, 'slot_code' => 'weapon', 'item_id' => $this->item('twig_bow')]);
        DB::table('user_items')->insert(['user_id' => 1, 'item_id' => $this->item('midnight_harvest_bells'), 'quantity' => 1]);
        DB::table('village_special_drop_tables')->insert(['village_id' => 1, 'normal_rate_bps' => 10000, 'rare_rate_bps' => 0]);
        DB::table('village_special_drop_items')->insert(['village_id' => 1, 'rarity' => 'normal', 'item_id' => $this->item('leaf_sickle'),
            'initial_quantity' => 2, 'remaining_quantity' => 2, 'weight' => 1]);
        $this->postJson(self::URL, $this->requestData('midnight_harvest_bells'))->assertOk()
            ->assertJsonPath('rewards.0.quantity', 8)->assertJsonPath('rewards.1.quantity', 1)->assertJsonPath('state.weight', 90);
        $this->assertDatabaseHas('village_special_drop_items', ['remaining_quantity' => 1]);
    }

    #[DataProvider('bells')]
    public function test_harvest_consumes_once_and_replays_the_same_reward(?string $bell, int $count): void
    {
        $this->getJson(self::URL)->assertOk()->assertJsonCount(3, 'bells')->assertJsonPath('bells.0.quantity', 0);
        if ($bell) {
            DB::table('user_items')->insert(['user_id' => 1, 'item_id' => $this->item($bell), 'quantity' => 1]);
        }
        $input = $this->requestData($bell);
        $this->postJson(self::URL, $input)->assertOk()->assertJsonPath('rewards.0.quantity', $count)
            ->assertJsonPath('state.next_sequence', 2)->assertJsonPath('state.weight', 10 * $count);
        $this->postJson(self::URL, $input)->assertOk()->assertJsonPath('rewards.0.quantity', $count);
        $this->assertDatabaseCount('character_harvests', 1);
        $this->assertDatabaseCount('user_items', 0);
        $this->assertDatabaseHas('character_items', ['item_id' => $this->item('rice'), 'quantity' => $count]);
    }

    public function test_remote_warehouse_movement_ownership_and_stock_are_enforced(): void
    {
        $code = 'golden_harvest_bells';
        DB::table('user_items')->insert(['user_id' => 1, 'item_id' => $this->item($code), 'quantity' => 1]);
        DB::table('characters')->where('id', 1)->update(['village_id' => 2]);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('bells.1.quantity', 0);
        $this->postJson(self::URL, $this->requestData($code, 1, 2))->assertConflict();
        $this->postJson(self::URL, $this->requestData(null))->assertConflict();
        DB::table('characters')->where('id', 1)->update(['destination_village_id' => 1]);
        $this->postJson(self::URL, $this->requestData(null, 1, 2))->assertConflict();
        $this->actingAs(User::findOrFail(2));
        $this->getJson(self::URL)->assertNotFound();
        $this->postJson(self::URL, $this->requestData($code, 1, 2))->assertNotFound();
        $this->assertDatabaseCount('character_harvests', 0);
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'quantity' => 1]);
    }

    public function test_full_bag_stops_next_harvest_and_limited_stock_is_drawn_only_once(): void
    {
        $code = 'midnight_harvest_bells';
        $rice = $this->item('rice');
        DB::table('character_items')->insert([['character_id' => 1, 'item_id' => $this->item($code), 'quantity' => 1],
            ['character_id' => 1, 'item_id' => $rice, 'quantity' => 9]]);
        DB::table('village_special_drop_tables')->insert(['village_id' => 1, 'normal_rate_bps' => 10000, 'rare_rate_bps' => 0]);
        DB::table('village_special_drop_items')->insert(['village_id' => 1, 'rarity' => 'normal', 'item_id' => $rice,
            'initial_quantity' => 3, 'remaining_quantity' => 3, 'weight' => 1]);
        $this->postJson(self::URL, $this->requestData($code))->assertOk()->assertJsonPath('rewards.0.quantity', 5)
            ->assertJsonPath('state.weight', 140)->assertJsonPath('rewards.0.village_bonus', true);
        $this->postJson(self::URL, $this->requestData(null, 2))->assertConflict();
        $this->postJson(self::URL, $this->requestData(null, 1))->assertConflict();
        $this->assertDatabaseHas('village_special_drop_items', ['remaining_quantity' => 2]);
    }
}

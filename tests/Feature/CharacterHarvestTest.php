<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\EquipmentInstance;
use App\Services\WarehouseStock;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CharacterHarvestTest extends TestCase
{
    private const URL = '/api/villages/home/expeditions';

    protected function setUp(): void
    {
        parent::setUp();
        // 並列テストだけはネットワークから隔離した使い捨てDBのソケットを指定する。
        if ($socket = getenv('EXPEDITION_TEST_SOCKET')) {
            $this->assertMatchesRegularExpression('~^/tmp/hivee-shop-mysql\.[A-Za-z0-9]+/mysql\.sock$~D', $socket);
            config(['database.default'=>'mysql', 'database.connections.mysql.unix_socket'=>$socket,
                'database.connections.mysql.database'=>'harvest_test', 'database.connections.mysql.username'=>'root',
                'database.connections.mysql.password'=>'', 'database.connections.mysql.url'=>null]);
        }
        // 独立したテストDB上で、抽選・在庫・限定品・受取記録を実際のDB取引で検証する。
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->unsignedBigInteger('village_id'); $t->softDeletes();
        });
        Schema::create('terrains', function (Blueprint $t) {
            $t->boolean('can_pass')->default(true); $t->decimal('movement_cost')->default(1);
            $t->string('code')->primary(); $t->string('name'); $t->boolean('is_developable')->default(true);
        });
        Schema::create('villages', function (Blueprint $t) {
            $t->string('hex_id'); $t->boolean('can_pass')->nullable();
            $t->id(); $t->string('name'); $t->string('terrain_code'); $t->boolean('is_developable')->nullable();
        });
        Schema::create('characters', function (Blueprint $t) {
            $t->id(); $t->string('name')->default('こはく'); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('village_id');
            $t->unsignedInteger('exp')->default(0); $t->unsignedInteger('level')->default(1); $t->unsignedInteger('specialty')->default(1);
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
        DB::table('villages')->insert([['id' => 1, 'name' => '所属村', 'hex_id' => 'home', 'terrain_code' => 'plain'],
            ['id' => 2, 'name' => '旅先', 'hex_id' => 'away', 'terrain_code' => 'plain']]);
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
        foreach (glob(database_path('migrations/2026_12_05_06000*_*.php')) as $file) {
            (require $file)->up();
        }
        (require database_path('migrations/2026_12_06_210000_create_harvest_expeditions.php'))->up();
        Schema::create('village_neighbors', function (Blueprint $t) {
            $t->string('hex_id'); $t->string('neighbor_hex_id');
        });
        DB::table('village_neighbors')->insert([['hex_id'=>'home','neighbor_hex_id'=>'away'], ['hex_id'=>'away','neighbor_hex_id'=>'home']]);
        \Illuminate\Support\Facades\Event::fake([\App\Events\ExperienceUpdated::class]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-06 09:00:00', 'UTC'));
        $this->actingAs(User::findOrFail(1));
    }

    private function item(string $code): int
    {
        return (int) DB::table('items')->where('code', $code)->value('id');
    }

    private function booking(int $fairy = 1, ?string $supply = null, string $mode = 'solo'): array
    {
        return ['reference' => (string) \Illuminate\Support\Str::uuid(), 'character_id' => $fairy, 'mode' => $mode,
            'supplies' => $supply ? [['item_id' => $this->item($supply), 'quantity' => 1]] : []];
    }

    private function clock(): void
    {
        app(\App\Services\ExpeditionClock::class)->settle();
    }

    public function test_legacy_inventory_migration_preserves_stacked_carried_and_equipped_gear(): void
    {
        $migration = require database_path('migrations/2026_12_05_060001_migrate_inventory_stock.php');
        $migration->down();
        $bow = $this->item('twig_bow');
        DB::table('user_items')->insert(['user_id' => 1, 'item_id' => $bow, 'quantity' => 3]);
        DB::table('character_items')->insert(['character_id' => 1, 'item_id' => $bow, 'quantity' => 2]);
        $slot = DB::table('character_equipment')->insertGetId(['character_id' => 1, 'slot_code' => 'weapon', 'item_id' => $bow]);
        $migration->up();
        $this->assertDatabaseCount('equipment_instances', 6);
        $this->assertSame(3, EquipmentInstance::stored(1)->count());
        $this->assertSame(2, EquipmentInstance::where('carrier_id', 1)->count());
        $this->assertSame(1, EquipmentInstance::where('equipment_id', $slot)->count());
        $this->assertDatabaseCount('user_items', 0);
        $this->assertDatabaseCount('character_items', 0);
        $migration->down();
        $this->assertDatabaseHas('user_items', ['item_id' => $bow, 'quantity' => 3]);
        $this->assertDatabaseHas('character_items', ['item_id' => $bow, 'quantity' => 2]);
        $this->assertDatabaseHas('character_equipment', ['id' => $slot, 'item_id' => $bow]);
    }

    public function test_inventory_keeps_copies_and_wearers_separate_and_currency_exact(): void
    {
        $this->getJson('/api/inventory')->assertOk()->assertJsonCount(0, 'items')->assertJsonPath('used', 0);
        WarehouseStock::change(1, $this->item('arca'), 9007199254740993);
        $weapon = $this->item('twig_bow');
        EquipmentInstance::grant(1, $weapon, 2);
        EquipmentInstance::grant(2, $weapon, 1);
        [$first, $second] = EquipmentInstance::stored(1)->orderBy('id')->pluck('id')->all();
        $equip = ['previous_item_id' => null, 'previous_instance_id' => null, 'item_id' => $weapon, 'instance_id' => $second];
        $url = '/api/characters/1/weapons';
        $this->putJson($url, array_replace($equip, ['instance_id' => EquipmentInstance::stored(2)->value('id')]))->assertConflict();
        $this->putJson($url, $equip)->assertNoContent();
        $this->putJson($url, $equip)->assertNoContent();
        $this->getJson('/api/inventory?user_id=2')->assertOk()->assertJsonCount(3, 'items')
            ->assertJsonPath('used', 1)->assertJsonPath('items.0.quantity', '9007199254740993')
            ->assertJsonPath('items.1.wearer', null)->assertJsonPath('items.2.wearer', 'こはく');
        $this->putJson($url, array_replace($equip, ['previous_item_id' => $weapon,
            'previous_instance_id' => $second, 'instance_id' => $first]))->assertNoContent();
        $this->assertSame([$second], EquipmentInstance::stored(1)->pluck('id')->all());
    }

    public function test_ticket_rate_change_preserves_previous_grants_and_applies_to_remaining_tickets(): void
    {
        $migration = require database_path('migrations/2026_12_05_060002_set_warehouse_ticket_expansion_to_five.php');
        $migration->down();
        $ticket = $this->item('warehouse_expansion_ticket');
        WarehouseStock::change(1, $ticket, 2);
        $use = fn () => $this->postJson('/api/inventory/uses', [
            'item_id' => $ticket, 'reference' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertOk();
        $use()->assertJsonPath('capacity', 210);
        $migration->up();
        $this->getJson('/api/inventory')->assertJsonPath('capacity', 210)
            ->assertJsonPath('items.0.quantity', '1')->assertJsonPath('items.0.use_effect.amount', 5);
        $use()->assertJsonPath('capacity', 215);
        $this->assertEquals([10, 5], DB::table('inventory_uses')->orderBy('id')->pluck('value')->all());
    }

    public function test_expansion_and_timed_other_item_only_consume_owned_stock_once(): void
    {
        $ticket = $this->item('warehouse_expansion_ticket');
        WarehouseStock::change(1, $this->item('rice'), 200);
        WarehouseStock::change(1, $ticket, 1);
        $reference = (string) \Illuminate\Support\Str::uuid();
        $input = ['item_id' => $ticket, 'reference' => $reference];
        $url = '/api/inventory/uses';
        $this->postJson($url, $input + ['expected_effect' => ['amount' => 10, 'seconds' => null]])->assertConflict();
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'item_id' => $ticket, 'quantity' => 1]);
        $this->assertDatabaseCount('inventory_uses', 0);
        $this->actingAs(User::findOrFail(2))->postJson($url, $input)->assertConflict();
        $confirmed = $input + ['expected_effect' => ['amount' => 5, 'seconds' => null]];
        $this->actingAs(User::findOrFail(1))->postJson($url, $confirmed)->assertOk()->assertJsonPath('capacity', 205)->assertJsonPath('used', 200);
        $this->postJson($url, $confirmed)->assertOk()->assertJsonPath('capacity', 205);
        $this->postJson($url, array_replace($input, ['item_id' => $this->item('rice')]))->assertConflict();
        $this->assertDatabaseCount('user_inventory_expansions', 1);
        $this->assertDatabaseCount('inventory_uses', 1);
        $other = DB::table('items')->insertGetId(['category_id' => 3, 'code' => 'test_charm', 'name' => '試験用の護符']);
        DB::table('consumable_effects')->insert(['item_id' => $other, 'effect_code' => 'warehouse_capacity', 'value' => 5, 'duration_seconds' => 60]);
        WarehouseStock::change(1, $other, 1);
        $input['reference'] = (string) \Illuminate\Support\Str::uuid();
        $this->postJson($url, array_replace($input, ['item_id' => $this->item('rice')]))->assertUnprocessable();
        $this->postJson($url, array_replace($input, ['item_id' => $other]))->assertOk()->assertJsonPath('capacity', 210);
        $this->travel(61)->seconds();
        $this->getJson('/api/inventory')->assertOk()->assertJsonPath('capacity', 205)->assertJsonPath('used', 200);
    }

    public function test_transfer_ticket_only_resets_the_confirmed_active_wait_and_never_duplicates_a_grant_or_use(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->timestamp('village_joined_at')->nullable(); $t->timestamps();
        });
        (require database_path('migrations/2026_12_05_070000_add_village_transfer_state_to_users.php'))->up();
        (require database_path('migrations/2026_12_05_070001_register_village_transfer_reset_ticket.php'))->up();
        $at = $this->freezeSecond();
        DB::table('users')->insert(['id' => 53, 'village_id' => 1, 'name' => 'テスト', 'village_joined_at' => $at]);
        $seed = new \Database\Seeders\VillageTransferTicketSeeder();
        $seed->run();
        $seed->run();
        $this->actingAs(User::findOrFail(53));
        $this->getJson('/api/inventory')->assertOk()->assertJsonPath('items.0.quantity', '10')->assertJsonPath('items.0.use_effect', null);
        $ticket = $this->item('village_transfer_reset_ticket');
        $payload = ['reference' => (string) \Illuminate\Support\Str::uuid(), 'item_id' => $ticket];
        $this->postJson('/api/inventory/uses', $payload)->assertConflict();
        $owner = DB::table('users')->where('id', 53);
        $owner->update(['village_transfer_available_at' => $at->copy()->addHours(3), 'village_transfer_token' => (string) \Illuminate\Support\Str::uuid()]);
        $effect = $this->getJson('/api/inventory')->assertOk()->json('items.0.use_effect');
        $payload['expected_effect'] = $effect;
        $this->travel(3)->hours();
        $this->postJson('/api/inventory/uses', $payload)->assertConflict();
        $owner->update(['village_transfer_available_at' => now()->addHours(3), 'village_transfer_token' => (string) \Illuminate\Support\Str::uuid()]);
        $this->postJson('/api/inventory/uses', $payload)->assertConflict();
        $payload['expected_effect'] = $this->getJson('/api/inventory')->json('items.0.use_effect');
        foreach ([1, 2] as $attempt) {
            $this->postJson('/api/inventory/uses', $payload)->assertOk()->assertJsonPath('items.0.quantity', '9')
                ->assertJsonPath('items.0.use_effect', null)->assertJsonPath('capacity', 200);
        }
        $this->assertNull($owner->value('village_transfer_available_at'));
        $this->assertEquals($at, User::findOrFail(53)->village_joined_at);
        $this->assertDatabaseCount('inventory_uses', 1);
        $this->assertDatabaseCount('inventory_grants', 1);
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
        $this->assertDatabaseCount('user_items', 0);
        $this->assertDatabaseHas('equipment_instances', ['item_id' => $this->item('twig_bow'), 'carrier_id' => null]);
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
        EquipmentInstance::grant(1, $weapon, 1);
        $url = '/api/characters/1/weapons';
        foreach ([3 - $affinity, $affinity] as $specialty) {
            DB::table('characters')->where('id', 1)->update(['specialty' => $specialty]);
            $this->getJson($url)->assertOk()->assertJsonPath('weapons.0.weapon.specialty', $affinity)->assertJsonCount(4, 'recipes');
            $change = ['previous_item_id' => null, 'item_id' => $weapon];
            $this->putJson($url, $change)->assertNoContent();
            $this->putJson($url, $change)->assertNoContent();
            $this->assertDatabaseCount('user_items', 0);
            $this->assertSame(120, \App\Services\WeaponEffects::count(\App\Services\WeaponEffects::active(\App\Models\Character::findOrFail(1)), 'bag_capacity', 110));
            $effects = \App\Services\WeaponEffects::active(\App\Models\Character::findOrFail(1));
            $this->assertSame($affinity === $specialty ? 2 : 1, \App\Services\WeaponEffects::count($effects, $stat, 1));
            $this->putJson($url, ['previous_item_id' => null, 'item_id' => null])->assertConflict();
            $this->putJson($url, ['previous_item_id' => $weapon, 'item_id' => null])->assertNoContent();
            $this->assertSame(110, \App\Services\WeaponEffects::count(\App\Services\WeaponEffects::active(\App\Models\Character::findOrFail(1)), 'bag_capacity', 110));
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
        $this->postJson('/api/villages/away/expeditions', $this->booking())->assertOk();
        $this->travel(90)->seconds(); $this->clock();
        $carriedCopy = EquipmentInstance::where('carrier_id', 1)->where('item_id', $weapon)->sole()->id;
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
        $this->assertGreaterThanOrEqual(201, DB::table('user_items')->where('item_id', $this->item('rice'))->value('quantity'));
        $this->putJson($url, $change)->assertNoContent();
        $this->assertDatabaseHas('character_equipment', ['character_id' => 1, 'item_id' => $weapon]);
        $this->assertNotNull(EquipmentInstance::findOrFail($carriedCopy)->equipment_id);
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
        $this->postJson(self::URL, $this->booking(1,'midnight_harvest_bells'))->assertOk();
        $this->travel(90)->seconds(); $this->clock();
        $qty = DB::table('user_items')->where('item_id',$this->item('rice'))->value('quantity');
        $this->assertContains((int) $qty,[8,10]);
        $this->assertDatabaseCount('equipment_instances', 1);
        $this->assertDatabaseHas('village_special_drop_items',['remaining_quantity'=>1]);
    }

    #[DataProvider('bells')]
    public function test_booking_reserves_and_consumes_once_and_pays_only_on_return(?string $bell,int $count): void
    {
        if ($bell) {
            WarehouseStock::change(1,$this->item($bell),1);
        }
        $input = $this->booking(1,$bell);
        $receipt = $this->postJson(self::URL,$input)->assertOk()->json('id');
        $this->postJson(self::URL,$input)->assertOk()->assertJsonPath('id',$receipt);
        if ($bell) $this->assertDatabaseHas('user_items',['reserved_quantity'=>1,'quantity'=>1]);
        $this->postJson(self::URL,$this->booking())->assertConflict();
        $this->travel(60)->seconds(); $this->clock();
        $this->assertDatabaseCount('user_items',0);
        $this->assertDatabaseHas('harvest_expeditions',['state'=>'outbound']);
        $this->travel(10)->seconds(); $this->clock();
        $this->assertDatabaseCount('character_exp_awards',0);
        $this->getJson('/api/expeditions')->assertOk()->assertJsonMissingPath('trips.0.members.0.rewards');
        $this->travel(10)->seconds(); $this->clock(); $this->clock();
        $this->assertDatabaseCount('character_exp_awards',1);
        $this->assertContains((int)DB::table('user_items')->sum('quantity'),[$count,$count+1]);
        $this->assertGreaterThanOrEqual(30*$count, DB::table('characters')->value('exp'));
        $this->assertNotEmpty($this->getJson('/api/expeditions')->json('trips.0.members.0.rewards'));
        $this->actingAs(User::findOrFail(2))->getJson('/api/expeditions')->assertJsonCount(0,'trips');
    }

    public function test_group_shared_nectar_full_departure_private_rewards_and_limited_priority(): void
    {
        $url = '/api/villages/away/expeditions';
        DB::table('characters')->insert([['id'=>2,'user_id'=>2,'village_id'=>1,'level'=>20],['id'=>3,'user_id'=>1,'village_id'=>1,'level'=>30]]);
        DB::table('villages')->where('id',2)->update(['can_pass'=>false]);
        WarehouseStock::change(1,$this->item('moonlight_nectar'),1);
        WarehouseStock::change(2,$this->item('leafdew_nectar'),1);
        DB::table('village_special_drop_tables')->insert(['village_id'=>2,'normal_rate_bps'=>10000,'rare_rate_bps'=>0]);
        DB::table('village_special_drop_items')->insert(['village_id'=>2,'rarity'=>'normal','item_id'=>$this->item('rice'),'initial_quantity'=>1,'remaining_quantity'=>1,'weight'=>1]);
        $id = $this->postJson($url,$this->booking(1,'moonlight_nectar','group'))->assertOk()->json('id');
        $join = "/api/expeditions/$id/members";
        $this->actingAs(User::findOrFail(2))->getJson('/api/expeditions')->assertJsonPath('trips.0.recruiting',true);
        $this->getJson($url.'?join='.$id)->assertOk()->assertJsonCount(1,'fairies');
        $this->postJson($join,$this->booking(2,'leafdew_nectar'))->assertConflict();
        $this->postJson($join,$this->booking(2))->assertOk();
        $this->actingAs(User::findOrFail(1))->postJson($join,$this->booking(3))->assertOk();
        $this->assertDatabaseHas('harvest_expeditions',['state'=>'outbound']);
        $this->travel(30)->seconds(); $this->clock();
        $members=$this->getJson('/api/expeditions')->assertOk()->json('trips.0.members');
        $this->assertTrue(collect($members[0]['rewards'])->contains('village_bonus',true));
        $this->assertArrayNotHasKey('rewards',$members[1]);
        $this->assertFalse(collect($members[2]['rewards'])->contains('village_bonus',true));
        $this->assertDatabaseCount('character_exp_awards',3);
    }

    public function test_two_simultaneous_applications_for_last_seat_consume_only_the_winners_stock(): void
    {
        if (!getenv('EXPEDITION_TEST_SOCKET')) {
            $this->markTestSkipped('独立したMariaDBで最後の便乗枠を同時に申し込むテスト');
        }
        foreach ([2,3,4] as $id) {
            DB::table('characters')->insert(['id'=>$id,'user_id'=>2,'village_id'=>1]);
        }
        $trip = $this->postJson('/api/villages/away/expeditions', $this->booking(1,null,'group'))->assertOk()->json('id');
        $this->actingAs(User::findOrFail(2))->postJson("/api/expeditions/$trip/members",$this->booking(2))->assertOk();
        WarehouseStock::change(2,$this->item('twin_harvest_bell'),2);
        $intents = [$this->booking(3,'twin_harvest_bell'), $this->booking(4,'twin_harvest_bell')];
        DB::disconnect();
        $workers = [];
        foreach ($intents as $intent) {
            [$read,$write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $pid = pcntl_fork();
            if ($pid === 0) {
                fclose($write);
                fread($read,1);
                try {
                    app(\App\Services\ExpeditionBooking::class)->book(User::findOrFail(2),$intent,null,$trip);
                    exit(0);
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    exit($e->getStatusCode()===409 ? 1 : 2);
                } catch (\Throwable $e) {
                    fwrite(STDERR, $e->getMessage());
                    exit(2);
                }
            }
            $this->assertGreaterThan(0,$pid);
            fclose($read);
            $workers[]=[$pid,$write];
        }
        foreach ($workers as [, $socket]) {
            fwrite($socket,'1'); fclose($socket);
        }
        $codes=[];
        foreach ($workers as [$pid]) {
            pcntl_waitpid($pid,$status);
            $codes[]=pcntl_wexitstatus($status);
        }
        sort($codes);
        $this->assertSame([0,1],$codes);
        $this->assertDatabaseCount('harvest_expedition_members',3);
        $this->assertDatabaseHas('harvest_expeditions',['state'=>'outbound']);
        $this->assertDatabaseHas('user_items',['quantity'=>1,'reserved_quantity'=>0]);
    }

    public function test_three_fairies_of_one_owner_each_share_three_draws_and_cannot_spend_a_reserved_bell_twice(): void
    {
        $url = '/api/villages/away/expeditions';
        DB::table('characters')->where('id', 1)->update(['level'=>20]);
        DB::table('characters')->insert([['id'=>2,'user_id'=>1,'village_id'=>1,'level'=>20],['id'=>3,'user_id'=>1,'village_id'=>1,'level'=>20]]);
        $code='midnight_harvest_bells';
        WarehouseStock::change(1,$this->item($code),1);
        $id=$this->postJson($url,$this->booking(1,$code,'group'))->assertOk()->json('id');
        $join="/api/expeditions/$id/members";
        $this->postJson($join,$this->booking(2,$code))->assertConflict();
        WarehouseStock::change(1,$this->item($code),2);
        $tooMany=$this->booking(2,$code);
        $tooMany['supplies'][0]['quantity']=2;
        $this->postJson($join,$tooMany)->assertUnprocessable();
        $this->postJson($join,$this->booking(2,$code))->assertOk();
        $this->postJson($join,$this->booking(3,$code))->assertOk();
        $this->assertDatabaseMissing('user_items',['item_id'=>$this->item($code)]);
        $this->travel(30)->seconds(); $this->clock();
        $this->assertSame(33, (int)DB::table('user_items')->where('item_id',$this->item('rice'))->sum('quantity'));
        foreach (\App\Models\HarvestExpeditionMember::all() as $member) {
            $this->assertSame(11, (int)collect($member->rewards)->sum('quantity'));
        }
    }

    public function test_overweight_return_keeps_every_item_and_blocks_only_the_next_expedition(): void
    {
        DB::table('characters')->where('id', 1)->update(['village_id' => 2]);
        DB::table('character_items')->insert(['character_id' => 1, 'item_id' => $this->item('rice'), 'quantity' => 10]);
        WarehouseStock::change(1, $this->item('midnight_harvest_bells'), 1);
        $this->postJson(self::URL, $this->booking(1, 'midnight_harvest_bells'))->assertOk();
        $this->travel(90)->seconds(); $this->clock();
        $this->assertGreaterThanOrEqual(14, DB::table('character_items')->sum('quantity'));
        $this->postJson(self::URL, $this->booking())->assertConflict();
        $this->getJson(self::URL)->assertJsonCount(0, 'fairies');
    }

    public function test_two_teams_catch_up_in_scheduled_arrival_order_and_break_ties_by_booking(): void
    {
        $url = '/api/villages/away/expeditions';
        DB::table('characters')->insert(['id' => 2, 'user_id' => 2, 'village_id' => 1]);
        DB::table('village_special_drop_tables')->insert(['village_id'=>2,'normal_rate_bps'=>10000,'rare_rate_bps'=>0]);
        DB::table('village_special_drop_items')->insert(['village_id'=>2,'rarity'=>'normal','item_id'=>$this->item('rice'),'initial_quantity'=>1,'remaining_quantity'=>1,'weight'=>1]);
        foreach (['group', 'solo'] as $firstMode) {
            DB::table('village_special_drop_items')->update(['remaining_quantity' => 1]);
            $this->actingAs(User::findOrFail(1));
            $a = $this->postJson($url, $this->booking(1, null, $firstMode))->assertOk()->json('id');
            $this->actingAs(User::findOrFail(2));
            $b = $this->postJson($url, $this->booking(2))->assertOk()->json('id');
            $this->travel(6)->minutes(); $this->clock();
            foreach ([$a, $b] as $id) {
                $items = \App\Models\HarvestExpeditionMember::where('expedition_id', $id)->sole()->rewards;
                $this->assertSame($id === ($firstMode === 'group' ? $b : $a), collect($items)->contains('village_bonus', true));
            }
        }
    }

    public function test_local_quota_is_per_fairy_reservations_can_be_cancelled_and_japan_midnight_starts_a_new_day(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-06 23:50:00', 'Asia/Tokyo'));
        $fairy = DB::table('characters')->insertGetId(['user_id'=>1, 'village_id'=>1]);
        $id = $this->postJson(self::URL, $this->booking())->assertOk()->json('id');
        $this->deleteJson("/api/expeditions/$id/members/1")->assertNoContent();
        for ($i=0; $i<3; $i++) {
            $this->postJson(self::URL, $this->booking())->assertOk();
            $this->travel(90)->seconds(); $this->clock();
        }
        $this->postJson(self::URL, $this->booking())->assertUnprocessable();
        $this->postJson(self::URL, $this->booking($fairy))->assertOk();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-07 00:00:00', 'Asia/Tokyo'));
        $this->postJson(self::URL, $this->booking())->assertOk();
        $this->assertDatabaseHas('harvest_expedition_members',['character_id'=>1,'local_day'=>'2026-12-07']);
    }

    public function test_remote_cancel_and_departure_deadline_and_local_daily_limit(): void
    {
        DB::table('characters')->where('id',1)->update(['village_id'=>2]);
        WarehouseStock::change(1,$this->item('midnight_harvest_bells'),1);
        $id=$this->postJson(self::URL,$this->booking(1,'midnight_harvest_bells','group'))->assertOk()->json('id');
        $edit = "/api/expeditions/$id/members/1";
        $this->putJson($edit,['supplies'=>[]])->assertNoContent();
        $this->assertDatabaseHas('user_items',['reserved_quantity'=>0,'quantity'=>1]);
        $this->putJson($edit,['supplies'=>[['item_id'=>$this->item('midnight_harvest_bells'),'quantity'=>1]]])->assertNoContent();
        $this->assertDatabaseHas('user_items',['reserved_quantity'=>1,'quantity'=>1]);
        $this->deleteJson($edit)->assertNoContent();
        $this->assertDatabaseHas('user_items',['reserved_quantity'=>0,'quantity'=>1]);
        $this->postJson(self::URL,$this->booking(1,'midnight_harvest_bells','group'))->assertOk();
        $this->travel(5)->minutes(); $this->clock();
        $this->assertDatabaseHas('harvest_expeditions',['state'=>'outbound']);
        $this->travel(30)->seconds(); $this->clock();
        $this->assertDatabaseCount('character_items',1);
        $this->postJson('/api/villages/away/expeditions',$this->booking(1,null,'group'))->assertUnprocessable();
        DB::table('characters')->where('id',1)->update(['village_id'=>1]);
        for ($i=0;$i<3;$i++) {
            $this->postJson(self::URL,$this->booking())->assertOk();
            $this->travel(90)->seconds(); $this->clock();
        }
        DB::table('characters')->where('id',1)->update(['village_id'=>2]);
        $this->postJson('/api/villages/away/expeditions',$this->booking())->assertUnprocessable()
            ->assertJsonPath('message','駐屯地での収穫は１日３回までです。');
        $this->travel(1)->day();
        $this->postJson('/api/villages/away/expeditions',$this->booking())->assertOk();
    }
}

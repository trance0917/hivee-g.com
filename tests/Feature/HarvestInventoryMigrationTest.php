<?php

namespace Tests\Feature;

use App\Models\Character;
use App\Models\CharacterEquipment;
use App\Models\CharacterItem;
use App\Models\EquipmentSet;
use App\Models\Item;
use App\Models\Terrain;
use App\Models\User;
use App\Models\UserItem;
use App\Enums\CharacterSpecialty;
use App\Services\HarvestDropCalculator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class HarvestInventoryMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['users', 'characters'] as $table) {
            Schema::create($table, fn (Blueprint $blueprint) => $blueprint->id());
        }
        foreach (['2026_09_09_233543', '2026_09_10_234428', '2026_09_13_123057', '2026_11_30_0100'] as $prefix) {
            foreach (glob(database_path("migrations/{$prefix}*.php")) as $path) {
                (require $path)->up();
            }
        }
    }

    public function test_migration_replaces_legacy_slots_and_restores_current_assignments_on_rollback(): void
    {
        DB::table('terrains')->insert([
            'code' => 'farmland', 'name' => 'テスト農地', 'can_pass' => false,
            'default_resources' => '[{"name":"米","rate":0.8,"item_id":"rice"},{"name":"野菜","rate":0.5,"item_id":"vegetable"}]',
        ]);
        $migration = require database_path('migrations/2026_11_30_010100_move_terrain_resources_to_harvest_items.php');
        $migration->up();
        $this->assertFalse(Schema::hasColumn('terrains', 'default_resources'));
        $this->assertDatabaseCount('items', 228);
        $this->assertDatabaseCount('terrain_harvest_items', 228);
        $farm = Terrain::findOrFail('farmland');
        $this->assertSame('テスト農地', $farm->name);
        $this->assertFalse($farm->can_pass);
        $rice = $farm->harvestSlots()->where(['specialty' => 2, 'rarity' => 'normal'])->firstOrFail()->item;
        $this->assertSame('rice', $rice->code);
        $this->assertSame(10, $rice->unit_weight);

        $migration->down();
        $resources = json_decode(DB::table('terrains')->where('code', 'farmland')->value('default_resources'), true);
        $this->assertSame(['item_id' => 'rice', 'name' => '米'], $resources['gatherer']['normal']);
        $resources['gatherer']['normal'] = ['item_id' => 'red_rice', 'name' => '赤米'];
        DB::table('terrains')->where('code', 'farmland')->update(['default_resources' => json_encode($resources)]);
        $migration->up();
        $this->assertDatabaseCount('terrain_harvest_items', 228);
        $this->assertSame('red_rice', $farm->harvestSlots()->where(['specialty' => 2, 'rarity' => 'normal'])->firstOrFail()->item->code);
    }

    public function test_category_rename_preserves_item_links_and_can_run_after_a_manual_rename(): void
    {
        $categoryId = DB::table('item_categories')->insertGetId(['code' => 'premium', 'name' => '課金品']);
        $itemId = DB::table('items')->insertGetId([
            'category_id' => $categoryId, 'code' => 'souvenir', 'name' => '記念品',
        ]);
        $migration = require database_path('migrations/2026_12_01_000000_rename_premium_item_category_to_other.php');
        $migration->up();
        $migration->up();

        $category = Item::findOrFail($itemId)->category;
        $this->assertSame($categoryId, $category->id);
        $this->assertSame('other', $category->code);
        $this->assertSame('その他', $category->name);
        $this->assertDatabaseCount('item_categories', 1);

        $migration->down();
        $this->assertDatabaseHas('item_categories', ['id' => $categoryId, 'code' => 'premium', 'name' => '課金品']);
    }

    public function test_equipment_is_separate_from_stock_and_a_slot_can_only_be_used_once(): void
    {
        $categoryId = DB::table('item_categories')->insertGetId(['code' => 'equipment', 'name' => '装備品']);
        $boots = DB::table('items')->insertGetId(['category_id' => $categoryId, 'code' => 'boots', 'name' => '旅の靴']);
        DB::table('equipment_definitions')->insert(['item_id' => $boots, 'slot_code' => 'feet']);
        DB::table('users')->insert(['id' => 1]);
        DB::table('characters')->insert(['id' => 1]);

        $owner = User::withoutGlobalScopes()->findOrFail(1);
        $fairy = Character::findOrFail(1);
        $owner->inventoryItems()->attach($boots, ['quantity' => 1]);
        $fairy->equippedItems()->attach($boots, ['slot_code' => 'feet']);
        $this->assertEquals(1, $owner->inventoryItems()->sum('quantity'));
        $this->assertInstanceOf(UserItem::class, $owner->inventoryItems()->firstOrFail()->pivot);
        $equipment = $fairy->equippedItems()->firstOrFail()->pivot;
        $this->assertInstanceOf(CharacterEquipment::class, $equipment);
        $this->assertSame('feet', $equipment->slot_code);
        $this->assertSame(0, $fairy->inventoryItems()->count());
        $fairy->inventoryItems()->attach($boots, ['quantity' => 3]);
        $stock = $fairy->inventoryItems()->firstOrFail()->pivot;
        $this->assertInstanceOf(CharacterItem::class, $stock);
        $this->assertSame(3, $stock->quantity);

        $this->expectException(UniqueConstraintViolationException::class);
        $fairy->equippedItems()->attach($boots, ['slot_code' => 'feet']);
    }

    public function test_items_link_to_their_effects_and_a_user_can_read_granted_capacity(): void
    {
        $category = DB::table('item_categories')->insertGetId(['code' => 'equipment', 'name' => '装備品']);
        $bootsId = DB::table('items')->insertGetId(['category_id' => $category, 'code' => 'boots', 'name' => '旅の靴']);
        $boots = Item::findOrFail($bootsId);
        $set = EquipmentSet::create(['code' => 'traveler', 'name' => '旅人の装束']);
        $definition = $boots->equipmentDefinition()->create(['slot_code' => 'feet', 'set_id' => $set->id]);
        $definition->effects()->create(['stat_code' => 'speed', 'operation' => 'percent', 'value' => '2.1250']);
        $set->effects()->create(['required_pieces' => 2, 'stat_code' => 'capacity', 'operation' => 'add', 'value' => 10]);

        $boots->load('equipmentDefinition.effects', 'equipmentDefinition.equipmentSet.effects');
        $this->assertTrue($definition->item->is($boots));
        $this->assertTrue($set->equipmentDefinitions->sole()->is($definition));
        $this->assertSame('2.1250', $boots->equipmentDefinition->effects->sole()->value);
        $this->assertSame(2, $boots->equipmentDefinition->equipmentSet->effects->sole()->required_pieces);

        $category = DB::table('item_categories')->insertGetId(['code' => 'consumable', 'name' => '消費品']);
        $ticketId = DB::table('items')->insertGetId(['category_id' => $category, 'code' => 'ticket', 'name' => '拡張券']);
        $ticket = Item::findOrFail($ticketId);
        $ticket->consumableEffects()->create(['effect_code' => 'expand', 'value' => 5]);
        $this->assertSame(5, $ticket->consumableEffects->sole()->value);
        $this->assertNull($ticket->equipmentDefinition);

        DB::table('users')->insert(['id' => 1]);
        $owner = User::withoutGlobalScopes()->findOrFail(1);
        $owner->inventoryExpansions()->create([
            'added_quantity' => 5, 'source_type' => 'item', 'grant_key' => 'ticket-1', 'granted_at' => '2026-11-30 12:00:00',
        ]);
        $grant = $owner->inventoryExpansions->sole();
        $this->assertSame(5, $grant->added_quantity);
        $this->assertSame('2026-11-30', $grant->granted_at->toDateString());
    }

    public function test_epic_catalog_and_drops_for_both_specialties(): void
    {
        (require database_path('migrations/2026_11_30_010100_move_terrain_resources_to_harvest_items.php'))->up();
        foreach (glob(database_path('migrations/2026_12_01_01000[0-2]_*.php')) as $path) {
            (require $path)->up();
        }
        $seed = require database_path('migrations/2026_12_01_010002_register_terrain_epics.php');
        $seed->up();
        $this->assertDatabaseCount('items', 266);
        $oldIds = DB::table('terrains')->orderBy('code')->pluck('epic_item_id', 'code');
        $migration = require database_path('migrations/2026_12_01_010003_move_epic_items_into_terrain_harvest_items.php');
        $migration->up();
        $migration->up();
        $this->assertFalse(Schema::hasColumn('terrains', 'epic_item_id'));
        $this->assertDatabaseCount('terrain_harvest_items', 266);
        $this->assertSame($oldIds->all(), DB::table('terrain_harvest_items')
            ->whereNull('specialty')->where('rarity', 'epic')->orderBy('terrain_code')->pluck('item_id', 'terrain_code')->all());

        $terrains = Terrain::with('harvestSlots.item.category')->get();
        foreach ($terrains as $terrain) {
            $this->assertCount(7, $terrain->harvestSlots);
            $epic = $terrain->harvestSlots->where('rarity', 'epic')->sole();
            $this->assertNull($epic->specialty);
            $this->assertNotEmpty($epic->item->description);
            $this->assertSame('harvest', $epic->item->category->code);
        }

        $farm = $terrains->firstWhere('code', 'farmland');
        config(['harvest.drop_rates.epic' => ['base' => 10_000, 'per_level' => 0]]);
        $calculator = new HarvestDropCalculator;
        foreach (CharacterSpecialty::cases() as $specialty) {
            $fairy = new Character(['specialty' => $specialty]);
            $fairy->level = 1;
            $this->assertSame('星粒稲の黄金穂', $calculator->drawItem($fairy, $farm)->name);
        }
        config(['harvest.drop_rates.epic.base' => 0, 'harvest.drop_rates.base_weights' => ['normal' => 1, 'rare' => 0, 'super_rare' => 0]]);
        $this->assertContains($calculator->drawItem($fairy, $farm)->name, ['イナゴ', '米']);

        try {
            DB::table('terrain_harvest_items')->insert([
                'terrain_code' => 'farmland', 'specialty' => null, 'rarity' => 'epic', 'item_id' => $oldIds['farmland'],
            ]);
            $this->fail('共通エピックが二重に登録されました。');
        } catch (UniqueConstraintViolationException) {
            $this->assertDatabaseCount('terrain_harvest_items', 266);
        }

        $migration->down();
        $this->assertDatabaseCount('terrain_harvest_items', 228);
        $this->assertSame($oldIds->all(), DB::table('terrains')->orderBy('code')->pluck('epic_item_id', 'code')->all());
    }

    public function test_unmapped_legacy_settings_survive_a_failed_migration(): void
    {
        $old = '[{"name":"特産品","rate":0.3,"item_id":"local_product"}]';
        DB::table('terrains')->insert(['code' => 'farmland', 'name' => '農地', 'default_resources' => $old]);
        $migration = require database_path('migrations/2026_11_30_010100_move_terrain_resources_to_harvest_items.php');
        try {
            $migration->up();
            $this->fail('独自設定を削除する前に移行を中止する必要があります。');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('farmland', $e->getMessage());
        }
        $this->assertSame($old, DB::table('terrains')->where('code', 'farmland')->value('default_resources'));
        $this->assertDatabaseCount('terrain_harvest_items', 0);
        $this->assertDatabaseCount('items', 0);
    }
}

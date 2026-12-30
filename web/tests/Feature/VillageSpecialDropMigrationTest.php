<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VillageSpecialDropMigrationTest extends TestCase
{
    private const SETTINGS = 'village_special_drop_tables';

    private const STOCK = 'village_special_drop_items';

    private const MIGRATIONS = [
        '2026_12_02_010000_create_village_special_drop_tables.php',
        '2026_12_02_010001_create_village_special_drop_items.php',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['villages', 'items'] as $table) {
            Schema::create($table, fn (Blueprint $blueprint) => $blueprint->id());
            DB::table($table)->insert([['id' => 1], ['id' => 2]]);
        }
        foreach (self::MIGRATIONS as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        DB::table(self::SETTINGS)->insert(['village_id' => 1, 'normal_rate_bps' => 9000, 'rare_rate_bps' => 1000]);
        DB::table(self::STOCK)->insert([
            'village_id' => 1, 'rarity' => 'normal', 'item_id' => 1,
            'initial_quantity' => 10, 'remaining_quantity' => 10,
        ]);
    }

    public static function invalidUpdates(): array
    {
        return [
            'combined rates exceed 100%' => [self::SETTINGS, ['rare_rate_bps' => 1001]],
            'negative rate' => [self::SETTINGS, ['normal_rate_bps' => -1]],
            'no initial stock' => [self::STOCK, ['initial_quantity' => 0, 'remaining_quantity' => 0]],
            'overdrawn' => [self::STOCK, ['remaining_quantity' => -1]],
            'above initial stock' => [self::STOCK, ['remaining_quantity' => 11]],
            'zero weight' => [self::STOCK, ['weight' => 0]],
            'unknown rarity' => [self::STOCK, ['rarity' => 'epic']],
            'unknown item' => [self::STOCK, ['item_id' => 3]],
            'village without settings' => [self::STOCK, ['village_id' => 2]],
        ];
    }

    #[DataProvider('invalidUpdates')]
    public function test_database_rejects_invalid_settings_or_stock(string $table, array $changes): void
    {
        $this->expectException(QueryException::class);
        DB::table($table)->update($changes);
    }

    public function test_same_item_can_only_be_placed_once_per_village_and_rarity(): void
    {
        $this->expectException(QueryException::class);
        DB::table(self::STOCK)->insert([
            'village_id' => 1, 'rarity' => 'normal', 'item_id' => 1,
            'initial_quantity' => 2, 'remaining_quantity' => 2,
        ]);
    }

    public function test_villages_have_independent_rates_and_multiple_items_and_can_roll_back(): void
    {
        DB::table(self::SETTINGS)->insert(['village_id' => 2, 'normal_rate_bps' => 500, 'rare_rate_bps' => 0]);
        $stock = ['rarity' => 'normal', 'initial_quantity' => 10, 'remaining_quantity' => 0];
        DB::table(self::STOCK)->insert([
            $stock + ['village_id' => 1, 'item_id' => 2],
            $stock + ['village_id' => 2, 'item_id' => 1],
        ]);
        DB::table('villages')->where('id', 1)->delete();
        $this->assertDatabaseCount(self::STOCK, 1);
        $this->assertDatabaseHas(self::STOCK, ['village_id' => 2, 'remaining_quantity' => 0, 'weight' => 1]);
        foreach (array_reverse(self::MIGRATIONS) as $file) {
            (require database_path('migrations/'.$file))->down();
        }
        $this->assertFalse(Schema::hasTable(self::STOCK));
        $this->assertFalse(Schema::hasTable(self::SETTINGS));
        $this->assertDatabaseCount('items', 2);
    }
}

<?php

namespace Tests\Feature;

use App\Enums\VillageDropSource;
use App\Services\VillageSpecialDrops;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class VillageGpsDropTest extends TestCase
{
    private const MIGRATION = 'migrations/2026_12_16_110000_create_village_gps_drops.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        foreach (['villages', 'items'] as $table) {
            Schema::create($table, fn (Blueprint $fields) => $fields->id());
            DB::table($table)->insert([['id' => 1], ['id' => 2]]);
        }
        foreach (['2026_12_02_010000_create_village_special_drop_tables', '2026_12_02_010001_create_village_special_drop_items',
            '2026_12_08_010000_register_village_collectibles'] as $file) {
            (require database_path("migrations/{$file}.php"))->up();
        }

        // 妖精用はすでに配布済みの状態でGPSの差分を適用する。
        DB::table('village_special_drop_tables')->insert(['village_id' => 1, 'normal_rate_bps' => 10000, 'rare_rate_bps' => 0]);
        DB::table('village_special_drop_items')->insert([
            'village_id' => 1, 'item_id' => 1, 'rarity' => 'normal', 'initial_quantity' => 5, 'remaining_quantity' => 2,
        ]);
        (require database_path(self::MIGRATION))->up();
    }

    private function placeGpsItem(int $item = 1): void
    {
        DB::table('village_gps_drop_tables')->insert(['village_id' => 1, 'normal_rate_bps' => 0, 'rare_rate_bps' => 10000]);
        DB::table('village_gps_drop_items')->insert([
            'village_id' => 1, 'item_id' => $item, 'rarity' => 'rare', 'initial_quantity' => 1, 'remaining_quantity' => 1,
        ]);
    }

    public function test_same_village_and_item_have_independent_rates_and_stock(): void
    {
        // 同じ村・同じ品目で両方式を100%の別レア度に固定し、確率に依存せず分離を確かめる。
        DB::transaction(function () {
            $this->assertNull(VillageSpecialDrops::draw(1, VillageDropSource::Gps));
            $this->placeGpsItem();
            $this->assertNull(VillageSpecialDrops::draw(2, VillageDropSource::Gps));
            [$item, $rarity] = VillageSpecialDrops::draw(1, VillageDropSource::Fairy);
            $this->assertSame(1, $item->id);
            $this->assertSame('normal', $rarity);
            $this->assertDatabaseHas('village_gps_drop_items', ['remaining_quantity' => 1]);

            [$item, $rarity] = VillageSpecialDrops::draw(1, VillageDropSource::Gps);
            $this->assertSame(1, $item->id);
            $this->assertSame('rare', $rarity);
            $this->assertNull(VillageSpecialDrops::draw(1, VillageDropSource::Gps));
            $this->assertDatabaseHas('village_gps_drop_items', ['remaining_quantity' => 0]);
            $this->assertDatabaseHas('village_special_drop_items', ['initial_quantity' => 5, 'remaining_quantity' => 1]);
        });
    }

    public function test_gps_only_item_stays_in_collection_after_removal_and_rollback(): void
    {
        // GPS専用の配置は終了後も図鑑の対象。設定削除や巻き戻しで妖精用在庫には触れない。
        $this->placeGpsItem(2);
        $this->assertDatabaseHas('items', ['id' => 2, 'is_village_collectible' => 1]);
        DB::table('village_gps_drop_tables')->where('village_id', 1)->delete();
        $this->assertDatabaseCount('village_gps_drop_items', 0);
        (require database_path(self::MIGRATION))->down();
        $this->assertFalse(Schema::hasTable('village_gps_drop_tables'));
        $this->assertFalse(Schema::hasTable('village_gps_drop_items'));
        $this->assertDatabaseHas('items', ['id' => 2, 'is_village_collectible' => 1]);
        $this->assertDatabaseHas('village_special_drop_items', ['initial_quantity' => 5, 'remaining_quantity' => 2]);
    }

    public function test_reward_rollback_restores_gps_stock(): void
    {
        $this->placeGpsItem();
        // 報酬の付与が確定しなかった場合、抽選済みの最後の1個も復元する。
        DB::beginTransaction();
        try {
            $this->assertNotNull(VillageSpecialDrops::draw(1, VillageDropSource::Gps));
            $this->assertDatabaseHas('village_gps_drop_items', ['remaining_quantity' => 0]);
        } finally {
            DB::rollBack();
        }
        $this->assertDatabaseHas('village_gps_drop_items', ['remaining_quantity' => 1]);
    }

    public static function invalidSettings(): array
    {
        return [
            'total exceeds 100%' => ['village_gps_drop_tables', ['normal_rate_bps' => 1]],
            'negative rate' => ['village_gps_drop_tables', ['normal_rate_bps' => -1]],
            'overdrawn' => ['village_gps_drop_items', ['remaining_quantity' => -1]],
            'excess stock' => ['village_gps_drop_items', ['remaining_quantity' => 2]],
            'zero weight' => ['village_gps_drop_items', ['weight' => 0]],
            'unknown rarity' => ['village_gps_drop_items', ['rarity' => 'epic']],
            'missing settings' => ['village_gps_drop_items', ['village_id' => 2]],
        ];
    }

    #[DataProvider('invalidSettings')]
    public function test_gps_constraints(string $table, array $changes): void
    {
        $this->placeGpsItem();
        $this->expectException(QueryException::class);
        DB::table($table)->update($changes);
    }
}

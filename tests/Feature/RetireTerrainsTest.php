<?php

namespace Tests\Feature;

use App\Services\SpiritTreePreference;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class RetireTerrainsTest extends TestCase
{
    private const MIGRATION = 'migrations/2026_12_22_010000_retire_terrains.php';

    // 移行定義の誤りも検出できるよう、移行先と対象地形はテストで独立に指定する。
    private const RETIRED = [
        'airport', 'amusement', 'castle', 'dam', 'hospital', 'landmark', 'mall',
        'metropolis', 'industrial', 'riverside', 'stadium', 'station', 'university',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::enableForeignKeyConstraints();

        // 旧地形と収穫枠を実際の初期データから作り、村と収穫物の外部キーを有効にして移行する。
        foreach (['users', 'characters'] as $table) {
            Schema::create($table, function (Blueprint $t) use ($table) {
                $t->id();
                $t->unsignedBigInteger('village_id');
                if ($table === 'characters') {
                    // 在庫の移行で装備中の妖精からユーザーを引く。
                    $t->foreignId('user_id')->constrained();
                }
            });
        }
        foreach ([
            '2026_09_09_233543', '2026_09_09_233544', '2026_09_10_234428', '2026_09_13_123057',
            '2026_11_28_222229', '2026_11_30_0100', '2026_11_30_010100',
            '2026_12_01_000000', '2026_12_01_01000', '2026_12_05_010002',
            '2026_12_05_050000', '2026_12_05_050001', '2026_12_05_060000', '2026_12_05_060001',
            '2026_12_06_210000', '2026_12_07_000000', '2026_12_08_010000_create_user_harvest_collection',
            '2026_12_16_110100', '2026_12_19_010000_create_spirit_tree_events',
        ] as $prefix) {
            foreach (glob(database_path("migrations/{$prefix}*.php")) as $path) {
                (require $path)->up();
            }
        }
        Schema::table('villages', function (Blueprint $t) {
            $t->boolean('is_territory_eligible')->nullable();
            $t->unsignedBigInteger('center_village_id')->nullable();
            $t->unsignedBigInteger('mayor_user_id')->nullable();
        });
        foreach ([...self::RETIRED, 'plain', 'ruin', 'park', 'forest'] as $index => $code) {
            DB::table('villages')->insert([
                'id' => $index + 1, 'hex_id' => 'cell-'.$code, 'terrain_code' => $code,
                'name' => '村'.$index, 'level' => 12, 'exp' => 12345,
                'latitude' => 34.5, 'longitude' => 135.5, 'can_pass' => null,
                'is_developable' => true, 'is_territory_eligible' => false,
                'center_village_id' => 1, 'mayor_user_id' => $index === 0 ? 7 : null,
            ]);
        }
        DB::table('users')->insert(['id' => 7, 'village_id' => 1]);
        DB::table('characters')->insert(['id' => 8, 'user_id' => 7, 'village_id' => 3]);

        // 川沿いの通常品、城のエピックと平地の通常品を同じ所有者の倉庫・カバン・図鑑に混在させる。
        foreach (['reed', 'moon_turret_tile', 'mugwort'] as $code) {
            $item = DB::table('items')->where('code', $code)->sole()->id;
            DB::table('user_items')->insert(['user_id' => 7, 'item_id' => $item, 'quantity' => 2]);
            DB::table('character_items')->insert(['character_id' => 8, 'item_id' => $item, 'quantity' => 3]);
            DB::table('user_harvest_collection')->insert(['user_id' => 7, 'item_id' => $item, 'harvested_quantity' => 5]);
        }
    }

    public function test_only_selected_terrain_codes_and_their_harvest_items_are_retired(): void
    {
        $this->assertDatabaseCount('terrains', 38);
        $this->assertDatabaseCount('terrain_harvest_items', 266);
        $removed = DB::table('terrain_harvest_items')->whereIn('terrain_code', self::RETIRED)->distinct()->pluck('item_id');
        $this->assertCount(91, $removed);
        $remaining = DB::table('items')->whereNotIn('id', $removed)->orderBy('id')->get()->all();
        $cells = DB::table('villages')->orderBy('id')->get();
        $park = (array) DB::table('terrains')->where('code', 'park')->sole();
        $park['name'] = '緑地';
        $mugwort = DB::table('items')->where('code', 'mugwort')->sole()->id;

        // 手動で差分を適用済みの環境でも、再実行で移行済みのマスや在庫が失われない。
        $migration = require database_path(self::MIGRATION);
        $migration->up();
        $migration->up();

        $this->assertDatabaseCount('terrains', 25);
        $this->assertDatabaseCount('terrain_harvest_items', 175);
        $this->assertFalse(DB::table('terrains')->whereIn('code', self::RETIRED)->exists());
        $this->assertSame($park, (array) DB::table('terrains')->where('code', 'park')->sole());
        $this->assertDatabaseCount('villages', $cells->count());
        foreach ($cells as $cell) {
            if (in_array($cell->terrain_code, self::RETIRED, true)) {
                $cell->terrain_code = $cell->terrain_code === 'castle' ? 'ruin' : 'plain';
            }
        }
        $this->assertEquals($cells->all(), DB::table('villages')->orderBy('id')->get()->all());
        $this->assertDatabaseHas('users', ['id' => 7, 'village_id' => 1]);
        $this->assertDatabaseHas('characters', ['id' => 8, 'village_id' => 3]);
        $this->assertEquals($remaining, DB::table('items')->orderBy('id')->get()->all());
        foreach (['user_items' => 2, 'character_items' => 3, 'user_harvest_collection' => 5] as $table => $quantity) {
            $field = $table === 'user_harvest_collection' ? 'harvested_quantity' : 'quantity';
            $this->assertDatabaseCount($table, 1);
            $this->assertDatabaseHas($table, ['item_id' => $mugwort, $field => $quantity]);
        }

        // ヨシの茎の条件だけを外し、既存武器の他の材料と数量は守る。
        $this->assertEqualsCanonicalizing([
            'twig_bow:hare_fur:1', 'bud_staff:mugwort:2', 'leaf_sickle:iron_ore:2',
        ], DB::table('craft_recipe_ingredients as d')->join('craft_recipes as r', 'r.id', '=', 'd.recipe_id')
            ->join('items as i', 'i.id', '=', 'd.item_id')->whereIn('r.code', ['twig_bow', 'bud_staff', 'leaf_sickle'])
            ->get(['r.code as recipe', 'i.code', 'd.quantity'])->map(fn ($row) => "{$row->recipe}:{$row->code}:{$row->quantity}")->all());
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_service_area_is_retired_separately_after_the_first_thirteen_terrains(): void
    {
        // 村長と住民のいる中心マスがサービスエリアのまま、先の13地形だけ移行済みの環境を再現する。
        DB::table('villages')->where('id', 1)->update(['terrain_code' => 'service-area']);
        (require database_path(self::MIGRATION))->up();
        $this->assertDatabaseCount('terrains', 25);
        $this->assertDatabaseHas('villages', ['id' => 1, 'terrain_code' => 'service-area']);
        $removed = DB::table('terrain_harvest_items')->where('terrain_code', 'service-area')->distinct()->pluck('item_id');
        $this->assertCount(7, $removed);
        $remaining = DB::table('items')->whereNotIn('id', $removed)->orderBy('id')->get()->all();
        $cells = DB::table('villages')->orderBy('id')->get();
        $cells->sole('id', 1)->terrain_code = 'plain';

        // 7品すべてを倉庫・カバン・図鑑に登録し、既存の平地の品だけが残ることを確認する。
        $stocks = [
            'user_items' => ['user_id' => 7, 'quantity' => 2],
            'character_items' => ['character_id' => 8, 'quantity' => 3],
            'user_harvest_collection' => ['user_id' => 7, 'harvested_quantity' => 5],
        ];
        foreach ($stocks as $table => $stock) {
            DB::table($table)->insert($removed->map(fn ($id) => ['item_id' => $id] + $stock)->all());
        }
        $mugwort = DB::table('items')->where('code', 'mugwort')->sole()->id;
        $migration = require database_path('migrations/2026_12_22_020000_retire_service_area.php');
        $migration->up();
        $migration->up();

        $this->assertDatabaseCount('terrains', 24);
        $this->assertDatabaseMissing('terrains', ['code' => 'service-area']);
        $this->assertDatabaseCount('terrain_harvest_items', 168);
        $this->assertDatabaseMissing('terrain_harvest_items', ['terrain_code' => 'service-area']);
        $this->assertEquals($cells->all(), DB::table('villages')->orderBy('id')->get()->all());
        $this->assertDatabaseHas('users', ['id' => 7, 'village_id' => 1]);
        $this->assertEquals($remaining, DB::table('items')->orderBy('id')->get()->all());
        foreach ($stocks as $table => $stock) {
            $this->assertDatabaseCount($table, 1);
            $this->assertDatabaseHas($table, ['item_id' => $mugwort] + $stock);
        }
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    private function prepareFantasyTerrainMigration(): Migration
    {
        // 旧地形のみのテストでは省略している現行の地形列を追加し、2回の廃止差分を先に適用する。
        Schema::table('terrains', function (Blueprint $t) {
            $t->unsignedSmallInteger('harvest_seconds')->nullable();
            $t->boolean('is_territory_eligible')->default(true);
        });
        (require database_path(self::MIGRATION))->up();
        (require database_path('migrations/2026_12_22_020000_retire_service_area.php'))->up();
        $this->assertDatabaseCount('terrains', 24);
        $this->assertDatabaseCount('terrain_harvest_items', 168);

        return require database_path('migrations/2026_12_22_030000_add_fantasy_terrains.php');
    }

    private function fantasyCatalog(): array
    {
        // 移行ファイルと共通の初期定義を読み、実際の枠・ID・表示情報と照合する。
        return json_decode(file_get_contents(database_path('data/2026_12_22_fantasy_terrains.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_six_new_terrains_get_seven_harvest_slots_each_without_reassigning_any_cell(): void
    {
        $migration = $this->prepareFantasyTerrainMigration();
        $cells = DB::table('villages')->orderBy('id')->get()->all();
        $oldItems = DB::table('items')->orderBy('id')->get();
        $codes = ['trench', 'cave', 'sacred-peak', 'sanctuary', 'demon-realm', 'great-farm'];
        $catalog = $this->fantasyCatalog();
        $migration->up();

        $this->assertDatabaseCount('terrains', 30);
        $this->assertDatabaseCount('items', $oldItems->count() + 42);
        $this->assertDatabaseCount('terrain_harvest_items', 210);
        $this->assertEquals($oldItems->all(), DB::table('items')->whereIn('id', $oldItems->pluck('id'))->orderBy('id')->get()->all());
        $slots = DB::table('terrain_harvest_items as h')->join('items as i', 'i.id', '=', 'h.item_id')
            ->join('item_categories as c', 'c.id', '=', 'i.category_id')->whereIn('h.terrain_code', $codes)
            ->get(['h.terrain_code', 'h.specialty', 'h.rarity', 'i.code', 'i.name', 'i.description',
                'i.rarity as item_rarity', 'i.unit_weight', 'c.code as category']);
        $this->assertCount(42, $slots->pluck('code')->unique());
        foreach ($codes as $code) {
            // 通行はできるが、開村の中心にも周囲6マスにも使えない。
            $this->assertDatabaseHas('terrains', ['code' => $code, 'can_pass' => 1,
                'is_developable' => 0, 'is_territory_eligible' => 0] + $catalog[$code]['terrain']);
            $rows = $slots->where('terrain_code', $code);
            $this->assertCount(7, $rows);
            $this->assertCount(1, $rows->whereNull('specialty')->where('rarity', 'epic'));
            foreach ($rows as $row) {
                $source = match ($row->specialty) {
                    1 => $catalog[$code]['harvest']['hunter'][$row->rarity],
                    2 => $catalog[$code]['harvest']['gatherer'][$row->rarity],
                    null => $catalog[$code]['harvest']['epic'],
                };
                $this->assertSame('harvest', $row->category);
                $this->assertSame($row->rarity, $row->item_rarity);
                $this->assertSame($source['code'], $row->code);
                $this->assertSame($source['name'], $row->name);
                $this->assertSame($source['description'], $row->description);
                $this->assertSame($source['weight'], $row->unit_weight);
            }
        }

        // 再実行でも運用中の収穫時間と重量を初期値に戻さず、マスの配置を守る。
        DB::table('terrains')->where('code', 'cave')->update(['harvest_seconds' => 123]);
        $item = $slots->first()->code;
        DB::table('items')->where('code', $item)->update(['unit_weight' => 17]);
        $migration->up();
        $this->assertDatabaseHas('terrains', ['code' => 'cave', 'harvest_seconds' => 123]);
        $this->assertDatabaseHas('items', ['code' => $item, 'unit_weight' => 17]);
        $this->assertDatabaseCount('terrain_harvest_items', 210);
        $this->assertEquals($cells, DB::table('villages')->orderBy('id')->get()->all());
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_lake_adds_seven_slots_after_the_six_terrains_without_reassigning_cells(): void
    {
        // 6地形の追加を済ませたDBに、湖だけを追加する。再適用してもマスや既存の収穫枠を変更しない。
        $this->prepareFantasyTerrainMigration()->up();
        $this->assertTerrainAddition('040000', 'lake', '湖', 31);
    }

    public function test_cemetery_adds_seven_slots_after_the_lake_without_reassigning_cells(): void
    {
        // 湖を実際に配置済みの状態から墓地を追加し、湖のマスや収穫枠が残ることも確認する。
        $this->prepareFantasyTerrainMigration()->up();
        (require database_path('migrations/2026_12_22_040000_add_lake_terrain.php'))->up();
        DB::table('villages')->where('id', 2)->update(['terrain_code' => 'lake']);
        $this->assertDatabaseCount('terrains', 31);
        $this->assertDatabaseCount('terrain_harvest_items', 217);
        $this->assertTerrainAddition('050000', 'cemetery', '墓地', 32);
    }

    private function assertTerrainAddition(string $time, string $code, string $name, int $terrainCount): void
    {
        // 湖と墓地は通行可・中心不可・周囲可。固定禁止の6地形とは別の差分で1地形ずつ増える。
        $cells = DB::table('villages')->orderBy('id')->get()->all();
        $slots = DB::table('terrain_harvest_items')->orderBy('item_id')->get()->all();
        $oldCount = DB::table('items')->count();
        $migration = require database_path("migrations/2026_12_22_{$time}_add_{$code}_terrain.php");
        $migration->up();
        $first = DB::table('terrain_harvest_items')->where('terrain_code', $code)->orderBy('item_id')->get()->all();
        $this->assertCount(7, $first);
        $migration->up();

        $this->assertDatabaseCount('terrains', $terrainCount);
        $this->assertDatabaseCount('items', $oldCount + 7);
        $this->assertDatabaseCount('terrain_harvest_items', $terrainCount * 7);
        $entry = json_decode(file_get_contents(database_path("data/2026_12_22_{$code}_terrain.json")), true, flags: JSON_THROW_ON_ERROR)[$code];
        $this->assertDatabaseHas('terrains', ['code' => $code, 'name' => $name, 'can_pass' => 1,
            'is_developable' => 0, 'is_territory_eligible' => 1] + $entry['terrain']);
        $this->assertEquals($cells, DB::table('villages')->orderBy('id')->get()->all());
        $this->assertEquals($first, DB::table('terrain_harvest_items')->where('terrain_code', $code)->orderBy('item_id')->get()->all());
        $this->assertEquals($slots, DB::table('terrain_harvest_items')->where('terrain_code', '<>', $code)
            ->orderBy('item_id')->get()->all());

        // 狩猟・採集の各3枠と共通エピックが、それぞれ別の収穫品を指すことを確認する。
        $rows = DB::table('terrain_harvest_items as h')->join('items as i', 'i.id', '=', 'h.item_id')
            ->join('item_categories as c', 'c.id', '=', 'i.category_id')->where('h.terrain_code', $code)
            ->where('c.code', 'harvest')->whereColumn('h.rarity', 'i.rarity')->get(['h.specialty', 'h.rarity', 'i.code']);
        $this->assertCount(7, $rows->pluck('code')->unique());
        foreach (['hunter' => 1, 'gatherer' => 2] as $group => $specialty) {
            foreach (['normal', 'rare', 'super_rare'] as $grade) {
                $this->assertSame($entry['harvest'][$group][$grade]['code'], $rows->where('specialty', $specialty)->sole('rarity', $grade)->code);
            }
        }
        $this->assertSame($entry['harvest']['epic']['code'], $rows->whereNull('specialty')->sole('rarity', 'epic')->code);
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_a_code_used_by_an_unrelated_item_rolls_back_the_new_terrains(): void
    {
        // 同一コードの別商品があるとき、先に追加した地形ごと元に戻す。
        $migration = $this->prepareFantasyTerrainMigration();
        $code = $this->fantasyCatalog()['great-farm']['harvest']['epic']['code'];
        DB::table('items')->insert(['code' => $code, 'name' => '別の品',
            'category_id' => DB::table('item_categories')->where('code', 'other')->sole()->id]);
        $this->assertBlockedWithoutChanges($migration);
    }

    public function test_preconfigured_harvest_slots_are_not_replaced_by_the_new_catalog(): void
    {
        // 地形だけ先に取り込んだ環境で独自の枠を割り当てていた場合は、残りの地形・品目も追加しない。
        $migration = $this->prepareFantasyTerrainMigration();
        DB::table('terrains')->insert(['code' => 'cave'] + $this->fantasyCatalog()['cave']['terrain']);
        DB::table('terrain_harvest_items')->insert([
            'terrain_code' => 'cave', 'specialty' => 2, 'rarity' => 'normal',
            'item_id' => DB::table('items')->where('code', 'mugwort')->sole()->id,
        ]);
        $this->assertBlockedWithoutChanges($migration);
    }

    public function test_pending_and_cached_rewards_keep_other_items_and_progress(): void
    {
        // 収穫済みのGPS結果と帰着前の遠征には、IDまたはコードで旧品を含む明細を残しておく。
        $ids = DB::table('items')->pluck('id', 'code');
        $kept = ['item_id' => $ids['mugwort'], 'code' => 'mugwort', 'quantity' => 3];
        $rewards = [['item_id' => $ids['reed'], 'quantity' => 1], $kept, ['code' => 'moon_turret_tile', 'quantity' => 1]];
        $request = (string) Str::uuid();
        DB::table('gps_harvest_states')->insert([
            'user_id' => 7, 'request_id' => $request, 'harvested_at' => '2026-12-22 01:00:00',
            'result' => json_encode(['village_id' => 3, 'rewards' => $rewards], JSON_THROW_ON_ERROR),
        ]);
        $trip = DB::table('harvest_expeditions')->insertGetId([
            'origin_id' => 1, 'target_id' => 3, 'mode' => 'solo', 'state' => 'returning', 'route' => '[]',
        ]);
        DB::table('harvest_expedition_members')->insert([
            'expedition_id' => $trip, 'character_id' => 8, 'user_id' => 7, 'reference' => (string) Str::uuid(),
            'fingerprint' => str_repeat('a', 64), 'host' => true, 'level' => 1, 'specialty' => 2,
            'equipment' => '[]', 'supplies' => '[]', 'exp' => 10, 'rewards' => json_encode($rewards, JSON_THROW_ON_ERROR),
        ]);

        (require database_path(self::MIGRATION))->up();

        $gps = DB::table('gps_harvest_states')->where('user_id', 7)->sole();
        $this->assertSame($request, $gps->request_id);
        $this->assertStringStartsWith('2026-12-22 01:00:00', $gps->harvested_at);
        $this->assertSame(['village_id' => 3, 'rewards' => [$kept]], json_decode($gps->result, true, flags: JSON_THROW_ON_ERROR));
        $this->assertDatabaseHas('harvest_expeditions', ['id' => $trip, 'state' => 'returning']);
        $member = DB::table('harvest_expedition_members')->where('expedition_id', $trip)->sole();
        $this->assertNull($member->settled_at);
        $this->assertSame(10, (int) $member->exp);
        $this->assertSame([$kept], json_decode($member->rewards, true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_only_periods_with_retired_preferences_are_redrawn_on_next_view(): void
    {
        // 12月19日からの5日間だけ、特別枠に城の収穫品を設定する。
        $this->travelTo(Carbon::parse('2026-12-22 12:00:00', 'Asia/Tokyo'));
        $ids = DB::table('items')->pluck('id', 'code');
        $picks = [
            ['item_id' => $ids['hare_fur'], 'special' => false],
            ['item_id' => $ids['iron_ore'], 'special' => false],
            ['item_id' => $ids['mugwort'], 'special' => false],
            ['item_id' => $ids['windbound_susuki'], 'special' => true],
        ];
        $previous = ['starts_on' => '2026-12-14', 'picks' => json_encode($picks, JSON_THROW_ON_ERROR)];
        $picks[3]['item_id'] = $ids['moon_turret_tile'];
        DB::table('spirit_tree_preferences')->insert([
            $previous, ['starts_on' => '2026-12-19', 'picks' => json_encode($picks, JSON_THROW_ON_ERROR)],
        ]);

        (require database_path(self::MIGRATION))->up();

        $this->assertDatabaseHas('spirit_tree_preferences', $previous);
        $this->assertDatabaseMissing('spirit_tree_preferences', ['starts_on' => '2026-12-19']);
        $current = SpiritTreePreference::current();
        $this->assertCount(4, $current);
        $this->assertNotContains('moon_turret_tile', array_column($current, 'code'));
        $this->assertSame($current, SpiritTreePreference::current());
    }

    public function test_an_item_shared_with_a_surviving_terrain_blocks_the_whole_migration(): void
    {
        // 管理者が平地にも同じ品を設定していた場合は、平地側の枠を勝手に削除しない。
        $reed = DB::table('items')->where('code', 'reed')->sole()->id;
        DB::table('terrain_harvest_items')->where(['terrain_code' => 'plain', 'specialty' => 2, 'rarity' => 'normal'])
            ->update(['item_id' => $reed]);
        $this->assertBlockedWithoutChanges();
    }

    public function test_removing_the_only_ingredient_must_not_make_an_item_free(): void
    {
        // 既存レシピが独自に調整されて材料がヨシの茎だけの場合も、移行全体を中止する。
        $recipe = DB::table('craft_recipes')->where('code', 'twig_bow')->sole()->id;
        $reed = DB::table('items')->where('code', 'reed')->sole()->id;
        DB::table('craft_recipe_ingredients')->where('recipe_id', $recipe)->where('item_id', '<>', $reed)->delete();
        $this->assertBlockedWithoutChanges();
    }

    private function assertBlockedWithoutChanges(?Migration $migration = null): void
    {
        $tables = ['terrains', 'villages', 'items', 'terrain_harvest_items', 'craft_recipe_ingredients',
            'user_items', 'character_items', 'user_harvest_collection'];
        $snapshot = fn () => array_map(fn (string $table) => DB::table($table)->orderBy('rowid')->get()->all(), $tables);
        $before = $snapshot();
        try {
            // 削除と追加のいずれでも、競合したら全テーブルを開始時点に戻す。
            $migration ??= require database_path(self::MIGRATION);
            $migration->up();
            $this->fail('他の設定を壊す移行が中止されませんでした。');
        } catch (RuntimeException $error) {
            // 欠落テーブルや外部キー違反による失敗を、意図した停止として扱わない。
            $this->assertNotInstanceOf(QueryException::class, $error);
        }
        $this->assertEquals($before, $snapshot());
    }
}

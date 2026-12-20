<?php

namespace Tests\Feature;

use App\Services\ReleaseWorldMap;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

final class ReleaseWorldMapTest extends TestCase
{
    private function payload(): array
    {
        // 過去の村名やレベルを含まない、出力ツールと同じ列構成の2マス。
        $a = '882e6105edfffff';
        $b = '882e61053bfffff';
        $flags = ['can_pass' => 1, 'is_developable' => 0, 'is_territory_eligible' => 1,
            'created_at' => null, 'updated_at' => null];
        $cell = $flags + ['terrain_code' => 'plain', 'prefecture_id' => 27, 'prefecture_name' => '大阪府',
            'latitude' => '34.7', 'longitude' => '135.48'];

        return ['format' => 'hivee-map-v1', 'terrains' => [$flags + [
            'code' => 'plain', 'name' => '平地', 'movement_cost' => '1.00', 'sort_order' => 1,
            'color' => '#ffffff', 'harvest_seconds' => 1,
        ]], 'villages' => [
            $cell + ['id' => 2, 'hex_id' => $a, 'neighbors' => [$b]],
            $cell + ['id' => 3, 'hex_id' => $b, 'neighbors' => [$a]],
        ]];
    }

    public function test_map_merges_by_hex_without_deleting_existing_cells_terrain_or_edges(): void
    {
        // 実DBを使わず、通常ドロップの連鎖削除とトランザクションの境界を確認する。
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        $db = DB::connection();
        $this->assertSame(':memory:', $db->getDatabaseName());
        $db->getPdo()->exec(<<<'SQL'
            PRAGMA foreign_keys = ON;
            CREATE TABLE terrains(code TEXT PRIMARY KEY, name TEXT, movement_cost TEXT, can_pass INTEGER,
                is_developable INTEGER, is_territory_eligible INTEGER, sort_order INTEGER, harvest_seconds INTEGER,
                color TEXT, created_at TEXT, updated_at TEXT);
            INSERT INTO terrains(code) VALUES ('plain'), ('other');
            CREATE TABLE terrain_harvest_items(terrain_code TEXT REFERENCES terrains(code) ON DELETE CASCADE);
            INSERT INTO terrain_harvest_items VALUES ('plain');
            CREATE TABLE villages(id INTEGER PRIMARY KEY, hex_id TEXT UNIQUE, terrain_code TEXT REFERENCES terrains(code),
                latitude TEXT, longitude TEXT, prefecture_id INTEGER, is_developable INTEGER, is_territory_eligible INTEGER,
                can_pass INTEGER, created_at TEXT, updated_at TEXT, name TEXT, level INTEGER DEFAULT 1, exp INTEGER DEFAULT 0);
            -- 転送元のID 2は本番では別マス。既存のID 9のマスは地形だけ更新される。
            INSERT INTO villages(id,hex_id,name,level,terrain_code) VALUES
                (2,'882e610533fffff','旧村',10,'other'),(9,'882e6105edfffff',NULL,1,'other');
            CREATE TABLE village_neighbors(hex_id TEXT,neighbor_hex_id TEXT, UNIQUE(hex_id,neighbor_hex_id));
            INSERT INTO village_neighbors VALUES ('882e610533fffff','882e6105edfffff'),('882e6105edfffff','882e610533fffff');
            SQL);
        $map = new ReleaseWorldMap(json_encode($this->payload()), [27 => '大阪府']);
        $db->beginTransaction();
        // 同じデータをもう一度取り込んでも既存のマスと経路を失わず、重複も作らない。
        $map->merge($db);
        $map->merge($db);
        $this->assertSame(3, $db->table('villages')->count());
        $this->assertSame('882e610533fffff', $db->table('villages')->where('id', 2)->value('hex_id'));
        $this->assertSame('other', $db->table('villages')->where('id', 2)->value('terrain_code'));
        $this->assertSame('plain', $db->table('villages')->where('id', 9)->value('terrain_code'));
        $this->assertSame(4, $db->table('village_neighbors')->count());
        $this->assertSame([1, 2, 2], $map->counts());
        $this->assertSame(2, $db->table('villages')->whereNull('name')->where('level', 1)->count());
        $this->assertSame(1, $db->table('terrain_harvest_items')->count());
        $this->assertSame(2, $db->table('terrains')->count());
        $db->rollBack();
        $this->assertSame('旧村', $db->table('villages')->where('id', 2)->value('name'));
    }

    public function test_rejects_play_columns_and_incomplete_edges(): void
    {
        // 書き込み前の検査だけで不正ファイルを拒否できること。
        foreach ([['mayor_user_id' => 9], ['neighbors' => []], ['prefecture_name' => '別の県']] as $change) {
            $data = $this->payload();
            $data['villages'][0] = $change + $data['villages'][0];
            try {
                new ReleaseWorldMap(json_encode($data), [27 => '大阪府']);
                $this->fail('不正な地図を受け付けました。');
            } catch (RuntimeException $error) {
                $this->assertNotEmpty($error->getMessage());
            }
        }
    }
}

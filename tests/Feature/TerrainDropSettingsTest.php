<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class TerrainDropSettingsTest extends TestCase
{
    public function test_terrain_drops_keep_the_seven_columns_even_for_missing_items_and_images(): void
    {
        // 管理画面で参照する4テーブルだけを、テスト用の一時DBに作る。
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->withoutVite();
        config(['settings.username' => 'editor', 'settings.password' => 'test']);
        $this->withBasicAuth('editor', 'test');
        foreach ([
            '2026_09_09_233543_create_terrains_table',
            '2026_09_10_234428_add_sort_order_to_terrains_table',
            '2026_09_13_123057_add_color_to_terrains_table',
            '2026_11_30_010000_create_item_categories_table',
            '2026_11_30_010001_create_items_table',
            '2026_11_30_010002_create_terrain_harvest_items_table',
            '2026_12_01_010000_add_description_to_items',
            '2026_12_01_010003_move_epic_items_into_terrain_harvest_items',
        ] as $migration) {
            (require database_path("migrations/{$migration}.php"))->up();
        }
        $url = '/settings/terrain-drops';
        $this->get($url)->assertOk()->assertViewHas('terrains', [])->assertSeeText('地形が登録されていません。');

        // 表示順が同じ地形、収穫品のない地形、未配置の品目、画像未制作の品目を同時に用意する。
        DB::table('terrains')->insert([
            ['code' => 'river', 'name' => '川', 'sort_order' => 2],
            ['code' => 'plain', 'name' => '平地', 'sort_order' => 2],
            ['code' => 'snow', 'name' => '雪原', 'sort_order' => 1],
        ]);
        DB::table('item_categories')->insert(['id' => 1, 'code' => 'harvest', 'name' => '収穫物']);
        DB::table('items')->insert([
            ['id' => 1, 'category_id' => 1, 'code' => 'mugwort', 'name' => 'ヨモギ', 'description' => '薬草', 'unit_weight' => 8],
            ['id' => 2, 'category_id' => 1, 'code' => 'test_no_image', 'name' => '試験用の羽', 'description' => null, 'unit_weight' => 5],
            ['id' => 3, 'category_id' => 1, 'code' => 'test_other', 'name' => '未配置の品', 'description' => null, 'unit_weight' => 7],
        ]);
        DB::table('terrain_harvest_items')->insert([
            ['terrain_code' => 'plain', 'specialty' => null, 'rarity' => 'epic', 'item_id' => 2],
            ['terrain_code' => 'plain', 'specialty' => 2, 'rarity' => 'normal', 'item_id' => 1],
            ['terrain_code' => 'plain', 'specialty' => 1, 'rarity' => 'rare', 'item_id' => 2],
            ['terrain_code' => 'river', 'specialty' => 2, 'rarity' => 'super_rare', 'item_id' => 1],
        ]);

        // 一覧の取得は地形や品目の数によらず1クエリ。未配置品は表に出さない。
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page = $this->get($url)->assertOk()->assertViewIs('settings.terrain-drops')->assertSee('地形別ドロップ一覧')
            ->assertSeeText('未設定')->assertSeeText('画像なし')->assertSeeText('試験用の羽')
            ->assertSeeText('ヨモギ')->assertDontSee('未配置の品');
        $this->assertCount(1, DB::getQueryLog());
        $terrains = $page->viewData('terrains');
        $this->assertSame(['snow', 'plain', 'river'], array_column($terrains, 'code'));
        $this->assertSame(array_fill(0, 7, null), array_column($terrains[0]['slots'], 'item'));
        $slots = $terrains[1]['slots'];
        $this->assertSame([1, 1, 1, 2, 2, 2, null], array_column($slots, 'specialty'));
        $this->assertSame(['normal', 'rare', 'super_rare', 'normal', 'rare', 'super_rare', 'epic'], array_column($slots, 'rarity'));
        $this->assertSame([null, 2, null, 1, null, null, 2], array_map(fn ($slot) => $slot['item']['id'] ?? null, $slots));
        $this->assertNull($slots[1]['item']['image_url']);
        $this->assertSame([
            'id' => 1, 'code' => 'mugwort', 'name' => 'ヨモギ', 'description' => '薬草', 'unit_weight' => 8,
            'image_url' => asset('assets/images/items/harvest/mugwort.webp'),
        ], $slots[3]['item']);
        $this->assertSame($slots[3]['item'], $terrains[2]['slots'][5]['item']);
    }
}

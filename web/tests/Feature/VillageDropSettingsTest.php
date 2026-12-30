<?php

namespace Tests\Feature;

use App\Enums\VillageDropSource;
use App\Services\VillageSpecialDrops;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class VillageDropSettingsTest extends TestCase
{
    private const URL = '/settings/village-drops';
    private const UMEDA = '882e61053bfffff';
    private const OTHER = '882e6105e1fffff';

    protected function setUp(): void
    {
        parent::setUp();
        // 管理画面が扱う村・品目・限定在庫だけをメモリ上に作る。既存の村は変更しない。
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->withoutVite();
        config(['settings.username' => 'editor', 'settings.password' => 'test']);

        foreach ([
            '2026_09_09_233543_create_terrains_table',
            '2026_09_09_233544_create_villages_table',
            '2026_11_30_010000_create_item_categories_table',
            '2026_11_30_010001_create_items_table',
            '2026_12_01_010000_add_description_to_items',
            '2026_12_02_010000_create_village_special_drop_tables',
            '2026_12_02_010001_create_village_special_drop_items',
            '2026_12_08_010000_register_village_collectibles',
            '2026_12_16_110000_create_village_gps_drops',
        ] as $migration) {
            (require database_path("migrations/{$migration}.php"))->up();
        }
        Schema::table('items', fn (Blueprint $t) => $t->string('rarity')->default('normal'));
        DB::table('terrains')->insert(['code' => 'plain', 'name' => '平地']);
        $terrain = ['terrain_code' => 'plain', 'latitude' => 34.70, 'longitude' => 135.50];
        DB::table('villages')->insert([
            ['id' => 1, 'hex_id' => self::UMEDA, 'name' => '梅田の村'] + $terrain,
            ['id' => 2, 'hex_id' => self::OTHER, 'name' => '隣の村'] + $terrain,
        ]);
        DB::table('item_categories')->insert(['id' => 1, 'code' => 'other', 'name' => 'その他']);
        DB::table('items')->insert([
            ['id' => 1, 'code' => 'umeda_copper_ticket', 'name' => '梅紋の銅札', 'category_id' => 1],
            ['id' => 2, 'code' => 'umeda_plum_amber', 'name' => '梅花の琥珀飾り', 'category_id' => 1],
        ]);
    }

    // 実際に取得した画面の版と、ブラウザが送る数値文字列で保存する。
    private function form(string $source = 'gps', string $hex = self::UMEDA): array
    {
        $page = $this->get(self::URL."?hex={$hex}&source={$source}")->assertOk();

        return [
            'version' => $page->viewData('version'),
            'normal_rate' => '0.29', 'rare_rate' => '99.71', 'items_complete' => '1',
            'items' => [
                ['item_id' => '1', 'rarity' => 'normal', 'weight' => '3', 'remaining_quantity' => '10'],
                ['item_id' => '2', 'rarity' => 'rare', 'weight' => '1', 'remaining_quantity' => '4'],
            ],
        ];
    }

    public function test_settings_require_authentication_and_can_find_a_village_by_name_or_hex(): void
    {
        $this->get(self::URL)->assertUnauthorized();
        $this->putJson(self::URL.'/'.self::UMEDA.'/gps')->assertUnauthorized();
        $this->withBasicAuth('editor', 'test');
        $this->get('/settings')->assertOk()->assertSee(self::URL);
        foreach (['梅田', substr(self::UMEDA, -8)] as $q) {
            $page = $this->get(self::URL.'?q='.urlencode($q))->assertOk()->assertViewHas('source', 'fairy');
            $this->assertSame([self::UMEDA], $page->viewData('villages')->pluck('hex_id')->all());
        }
    }

    public function test_map_selection_opens_the_chosen_village_and_method_without_saving(): void
    {
        // 検索条件に含まれないマスも地図から選択でき、収穫方法を決めるまで保存しない。
        $this->withBasicAuth('editor', 'test');
        $this->get(self::URL.'?q=梅田')->assertOk()
            ->assertSee('地図から選ぶ')->assertSee('data-hex="'.self::UMEDA.'"', false)
            ->assertSee('id="village-map-picker"', false)
            ->assertSee('name="source" value="fairy" disabled', false)
            ->assertSee('name="source" value="gps" disabled', false);
        foreach (['fairy', 'gps'] as $method) {
            $this->get(self::URL.'?q=梅田&hex='.self::OTHER.'&source='.$method)->assertOk()
                ->assertSee('id="selected-village">隣の村', false)
                ->assertSee(self::URL.'/'.self::OTHER.'/'.$method)
                ->assertViewHas('source', $method);
        }
        $this->assertDatabaseCount('village_special_drop_tables', 0);
        $this->assertDatabaseCount('village_gps_drop_tables', 0);
    }

    public function test_each_village_and_source_has_independent_rates_and_stock(): void
    {
        $this->withBasicAuth('editor', 'test');
        $url = self::URL.'/'.self::UMEDA;
        $fairy = $this->form('fairy');
        $gps = $this->form();
        $fairy['normal_rate'] = '25';
        $fairy['rare_rate'] = '10';
        $fairy['items'][0]['remaining_quantity'] = '18';
        $this->put($url.'/fairy', $fairy)->assertRedirect()->assertSessionHasNoErrors();

        // 妖精枠を保存してもGPS枠の編集中の版は有効。同じ品目を異なるレア度に置くこともできる。
        $gps['items'][1]['item_id'] = '1';
        $this->put($url.'/gps', $gps)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('village_special_drop_tables', ['village_id' => 1, 'normal_rate_bps' => 2500, 'rare_rate_bps' => 1000]);
        $this->assertDatabaseHas('village_gps_drop_tables', ['village_id' => 1, 'normal_rate_bps' => 29, 'rare_rate_bps' => 9971]);
        $this->assertDatabaseHas('village_special_drop_items', ['item_id' => 1, 'remaining_quantity' => 18]);
        $this->assertDatabaseHas('village_gps_drop_items', ['item_id' => 1, 'rarity' => 'normal', 'weight' => 3,
            'remaining_quantity' => 10, 'initial_quantity' => 10]);
        $this->assertDatabaseHas('village_gps_drop_items', ['item_id' => 1, 'rarity' => 'rare', 'remaining_quantity' => 4]);

        // 設定を再表示したときも、選択中の方式の確率と在庫だけが編集欄に出る。
        $page = $this->get(self::URL.'?hex='.self::UMEDA.'&source=gps')->assertOk();
        $page->assertViewHas('normalRate', '0.29')->assertViewHas('rareRate', '99.71');
        $this->assertSame(10, collect($page->viewData('stock'))->firstWhere('rarity', 'normal')['remaining_quantity']);
        $this->get(self::URL.'?hex='.self::UMEDA)->assertOk()->assertViewHas('normalRate', '25.00');

        $this->put(self::URL.'/'.self::OTHER.'/gps', $this->form('gps', self::OTHER))->assertSessionHasNoErrors();
        // GPS枠の配置を解除しても、同じ村の妖精と隣村のGPSはそのまま。
        $clear = $this->form();
        unset($clear['items']);
        $clear['normal_rate'] = $clear['rare_rate'] = '0';
        $this->put($url.'/gps', $clear)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('village_gps_drop_tables', ['village_id' => 1]);
        $this->assertDatabaseMissing('village_gps_drop_items', ['village_id' => 1]);
        $this->assertDatabaseHas('village_gps_drop_items', ['village_id' => 2, 'remaining_quantity' => 10]);
        $this->assertDatabaseHas('village_special_drop_items', ['village_id' => 1, 'remaining_quantity' => 18]);
    }

    public function test_stale_editor_cannot_restore_consumed_stock_and_restock_preserves_issued_count(): void
    {
        $this->withBasicAuth('editor', 'test');
        $url = self::URL.'/'.self::UMEDA.'/gps';
        $initial = $this->form();
        $initial['normal_rate'] = '100';
        $initial['rare_rate'] = '0';
        $this->put($url, $initial)->assertRedirect()->assertSessionHasNoErrors();
        $stale = $this->form();
        // 開いた後にGPS抽選が3回成立した状態を再現する。ノーマル100％で当選品は1種類。
        for ($i = 0; $i < 3; $i++) {
            $draw = DB::transaction(fn () => VillageSpecialDrops::draw(1, VillageDropSource::Gps));
            $this->assertNotNull($draw);
            $this->assertSame(1, $draw[0]->id);
        }
        $stale['normal_rate'] = '0';
        $this->putJson($url, $stale)->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertDatabaseHas('village_gps_drop_tables', ['normal_rate_bps' => 10000]);
        $this->assertDatabaseHas('village_gps_drop_items', ['item_id' => 1, 'remaining_quantity' => 7]);

        $fresh = $this->form();
        $fresh['items'][0]['remaining_quantity'] = '12';
        $fresh['items'][1]['remaining_quantity'] = '0';
        $this->put($url, $fresh)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('village_gps_drop_items', ['item_id' => 1, 'initial_quantity' => 15, 'remaining_quantity' => 12]);
        $this->assertDatabaseHas('village_gps_drop_items', ['item_id' => 2, 'initial_quantity' => 4, 'remaining_quantity' => 0]);
    }

    public function test_version_is_bound_to_both_village_and_source_even_before_first_registration(): void
    {
        $this->withBasicAuth('editor', 'test');
        $data = $this->form();
        foreach ([self::UMEDA.'/fairy', self::OTHER.'/gps'] as $target) {
            $this->putJson(self::URL.'/'.$target, $data)->assertUnprocessable()->assertJsonValidationErrors('version');
        }
        $this->assertDatabaseCount('village_special_drop_tables', 0);
        $this->assertDatabaseCount('village_gps_drop_tables', 0);
    }

    public function test_invalid_rates_items_and_incomplete_requests_leave_existing_settings_intact(): void
    {
        $this->withBasicAuth('editor', 'test');
        $url = self::URL.'/'.self::UMEDA.'/fairy';
        $this->put($url, $this->form('fairy'))->assertSessionHasNoErrors();
        $data = $this->form('fairy');
        [$row, $rare] = $data['items'];
        // フォームの末尾が途切れたリクエストは、意図した全削除と区別する。
        $truncated = ['version' => $data['version'], 'normal_rate' => '0', 'rare_rate' => '0'];
        $this->putJson($url, $truncated)->assertUnprocessable()->assertJsonValidationErrors('items_complete');
        // 片方の枠だけを変え、もう片方の不足で偶然エラーにならないようにする。
        foreach ([
            ['normal_rate' => '0.30'], ['normal_rate' => '-1'], ['rare_rate' => '1.001'],
            ['items' => [$row]],
            // 1行目の変更後に重複が判明しても、確率と残数の両方をロールバックする。
            ['rare_rate' => '50', 'items' => [['remaining_quantity' => 3] + $row, $row, $rare]],
            ['items' => [['item_id' => 999] + $row, $rare]],
            ['items' => [['rarity' => 'epic'] + $row, $rare]],
            ['items' => [['weight' => 0] + $row, $rare]],
            ['items' => [['remaining_quantity' => -1] + $row, $rare]],
            ['items' => [['item_id' => 2, 'remaining_quantity' => 0] + $row, $rare]],
        ] as $invalid) {
            $this->putJson($url, $invalid + $data)->assertUnprocessable();
        }
        $this->assertDatabaseHas('village_special_drop_tables', ['normal_rate_bps' => 29, 'rare_rate_bps' => 9971]);
        $this->assertDatabaseCount('village_special_drop_items', 2);
        $this->assertDatabaseHas('village_special_drop_items', ['item_id' => 1, 'weight' => 3, 'remaining_quantity' => 10]);
    }
}

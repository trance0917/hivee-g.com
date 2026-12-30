<?php

namespace Tests\Feature;

use App\Models\Terrain;
use App\Models\User;
use App\Models\Village;
use App\Services\VillageTerritory;
use App\Services\VillageTravelRoutes;
use Illuminate\Support\Facades\DB;

trait VillageFoundingScenarios
{
    // 実際の解像度8で、中心は別でも周辺の1マスだけが重なる配置。
    private const CENTER_A = '882e6105edfffff';
    private const CENTER_B = '882e610511fffff';
    private const RING_A = ['882e610517fffff', '882e61053bfffff', '882e610533fffff', '882e6105e5fffff', '882e6105e1fffff', '882e6105e9fffff'];
    private const RING_B = ['882e610519fffff', '882e61051dfffff', '882e610515fffff', '882e610517fffff', '882e610513fffff', '882e61051bfffff'];
    private const MAP = '/api/world/villages?selection=1&south=34.69&north=34.71&west=135.48&east=135.50';

    private function prepareLand(): void
    {
        // 現行の地形では神社と寺院を周囲に含められない。緑地は周囲として利用できる。
        foreach (['farmland' => '農地', 'river' => '川', 'bridge' => '橋', 'shallow_sea' => '浅瀬',
            'mountain' => '山', 'shrine' => '神社', 'temple' => '寺院', 'park' => '緑地'] as $code => $name) {
            DB::table('terrains')->insert([
                'code' => $code, 'name' => $name, 'is_developable' => $code === 'farmland',
                'is_territory_eligible' => ! in_array($code, ['shrine', 'temple'], true),
            ]);
        }
        $outer = array_combine(self::RING_A, ['plain', 'plain', 'shallow_sea', 'mountain', 'mountain', 'mountain']);
        // 地図の取得範囲に中心しか含まれなくても、範囲外の隣接地まで調べる。
        $cells = [self::CENTER_A => 'farmland', self::CENTER_B => 'plain'] + $outer + array_fill_keys(self::RING_B, 'river');
        foreach ($cells as $hex => $code) {
            DB::table('villages')->insert([
                'hex_id' => $hex, 'terrain_code' => $code, 'center_village_id' => null,
                'latitude' => $hex === self::CENTER_A ? 34.6995 : 34.6852, 'longitude' => 135.4867,
            ]);
        }
        foreach ([self::CENTER_A => self::RING_A, self::CENTER_B => self::RING_B] as $center => $neighbors) {
            foreach ($neighbors as $hex) {
                DB::table('village_neighbors')->insert([
                    ['hex_id' => $center, 'neighbor_hex_id' => $hex],
                    ['hex_id' => $hex, 'neighbor_hex_id' => $center],
                ]);
            }
        }
    }

    public function test_selection_limit_does_not_consume_membership_or_first_character_attempts(): void
    {
        // 候補確認を使い切っても、開村とその直後の妖精作成は独立して確定できる。
        $this->freezeSecond();
        $this->prepareLand();
        $this->actingAs(User::create(['name' => '村探し']));
        $url = '/api/villages/'.self::CENTER_A;
        for ($n = 0; $n < 120; $n++) {
            $version = $this->getJson($url.'/selection')->assertOk()->json('version');
        }
        $this->getJson($url.'/selection')->assertStatus(429);
        $this->postJson($url.'/found', ['version' => $version])->assertOk();
        $this->postJson('/api/characters', ['name' => '若葉', 'specialty' => 1])->assertOk()->assertJsonCount(1, 'characters');
        $this->actingAs(User::create(['name' => '入村希望']));
        $this->getJson($url.'/selection')->assertOk()->assertJsonPath('kind', 'join');
        $this->postJson($url.'/join')->assertOk();
    }

    public function test_world_map_groups_the_seven_cells_until_the_village_disbands(): void
    {
        $this->freezeSecond();
        $this->createHarvestPreviewTables();
        $this->prepareLand();
        $this->actingAs(User::create(['name' => '村長さん']));
        $url = '/api/villages/'.self::CENTER_A;
        $version = $this->getJson($url.'/selection')->assertOk()->json('version');
        $this->postJson($url.'/found', ['version' => $version])->assertOk();

        // 通常の地図は所属のある7マスだけに同じ中心を付け、精霊樹は中央の1本だけにする。
        $map = '/api/world/villages?south=34.68&north=34.71&west=135.48&east=135.50';
        // 静的地形を持つ端末にも、領域全体を同じ中心に結び付けて渡す。
        $dynamic = collect($this->getJson($map.'&layer=dynamic')->assertOk()->json('cells'));
        $this->assertEqualsCanonicalizing([self::CENTER_A, ...self::RING_A],
            $dynamic->where('center_hex_id', self::CENTER_A)->pluck('hex_id')->all());
        $cells = collect($this->getJson($map)->assertOk()->json())->keyBy('hex_id');
        $this->assertEqualsCanonicalizing([self::CENTER_A, ...self::RING_A],
            $cells->where('center_hex_id', self::CENTER_A)->keys()->all());
        $this->assertSame([self::CENTER_A], $cells->where('is_developable', true)->keys()->all());
        $this->assertArrayNotHasKey('center_hex_id', $cells[self::CENTER_B]);
        $this->assertArrayNotHasKey('can_found', $cells[self::CENTER_A]);
        // 精霊樹を増やさずに、周囲と未開村の土地でも旗を有効にする。
        $this->assertTrue($cells[self::CENTER_B]['can_station']);
        $this->assertTrue($cells[self::RING_A[0]]['can_station']);
        $this->assertFalse($cells[self::RING_A[2]]['can_station']);

        // 定期処理の実行前でも期限を過ぎた村の周囲が地図に残らない。
        DB::table('villages')->where('hex_id', self::CENTER_A)->update(['disbands_at' => now()]);
        $expired = collect($this->getJson($map)->assertOk()->json());
        $this->getJson($map.'&layer=dynamic')->assertJsonFragment(['expired' => true]);
        $this->assertCount($cells->count(), $expired);
        $this->assertCount(0, $expired->where('center_hex_id', self::CENTER_A));
    }

    public function test_founding_claims_seven_cells_and_joining_keeps_the_current_mayor(): void
    {
        $this->prepareLand();
        $founder = User::create(['name' => '村長さん']);
        $this->actingAs($founder);
        $url = '/api/villages/'.self::CENTER_A;
        $this->getJson(self::MAP)->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.can_found', true)->assertJsonPath('0.center_hex_id', null);
        // 初回選択の候補は地形ファイルから推測せず、画面外の隣接地もサーバーで照合する。
        $this->getJson(self::MAP.'&layer=dynamic')->assertOk()->assertJsonCount(1, 'cells')
            ->assertJsonPath('cells.0.can_found', true)->assertJsonMissingPath('cells.0.terrain_code');
        $this->postJson($url.'/join')->assertUnprocessable();
        $selection = $this->getJson($url.'/selection')->assertOk()->assertJsonPath('kind', 'found')
            ->assertJsonPath('name', '農地')->assertJsonPath('terrain_name', '農地')->assertJsonCount(7, 'cells')->json();
        $this->assertNull($founder->fresh()->village_id);
        // 中心の農地には加算せず、同じ周辺地形だけ5%ずつ合算する。
        $this->assertEqualsCanonicalizing([
            ['code' => 'plain', 'name' => '平地', 'count' => 2, 'percent' => 10],
            ['code' => 'shallow_sea', 'name' => '浅瀬', 'count' => 1, 'percent' => 5],
            ['code' => 'mountain', 'name' => '山', 'count' => 3, 'percent' => 15],
        ], $selection['bonus_terrains']);
        $input = ['version' => $selection['version'], 'mayor_user_id' => 999, 'cells' => []];
        $this->postJson($url.'/found', $input)->assertOk()->assertJsonPath('user.village_naming_pending', true);
        $home = $founder->fresh()->village;
        $this->assertSame(self::CENTER_A, $home->hex_id);
        $this->assertSame($founder->id, $home->mayor_user_id);
        $this->assertNotNull($home->founded_at);
        $this->assertEqualsCanonicalizing([self::CENTER_A, ...self::RING_A],
            DB::table('villages')->where('center_village_id', $home->id)->pluck('hex_id')->all());
        $this->travel(1)->minute();
        $this->postJson($url.'/found', $input)->assertOk();
        $this->assertEquals($home->founded_at, $home->fresh()->founded_at);
        $this->getJson(self::MAP)->assertOk()->assertJsonPath('0.can_found', false)
            ->assertJsonPath('0.center_hex_id', self::CENTER_A)->assertJsonPath('0.is_developable', true);

        // 周囲マスから選択すると中心に案内する。直接その土地に入村するPOSTは受理しない。
        $outer = '/api/villages/'.self::RING_A[0];
        $home->update(['name' => '山川村']);
        $second = User::create(['name' => '二人目']);
        $this->actingAs($second);
        $info = $this->getJson($outer.'/selection')->assertOk()->assertJsonPath('kind', 'join')
            ->assertJsonPath('hex_id', self::CENTER_A)->assertJsonPath('name', '山川村')->assertJsonPath('mayor_name', '村長さん')
            ->assertJsonPath('residents_count', 1)->assertJsonCount(7, 'cells')->json();
        $this->assertEqualsCanonicalizing($selection['bonus_terrains'], $info['bonus_terrains']);
        $this->postJson($outer.'/join')->assertUnprocessable();
        $this->postJson($url.'/join')->assertOk()->assertJsonPath('user.village_id', $home->id);
        $this->getJson($url)->assertOk()->assertJsonPath('mayor_name', '村長さん')->assertJsonPath('residents_count', 2);
        // 村長が交代した場合、村詳細と村選択はどちらも現在の村長を参照する。
        $home->update(['mayor_user_id' => $second->id]);
        $this->getJson($url)->assertOk()->assertJsonPath('mayor_name', '二人目')->assertJsonPath('mayor_user_id', $second->id);
        $this->getJson($outer)->assertOk()->assertJsonPath('mayor_user_id', $second->id);
        // 村長名と一覧の印は交代後のユーザーIDを使い、同名でも取り違えない。
        $founder->update(['name' => '二人目']);
        $roster = collect($this->getJson($url.'/residents')->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($roster[$second->id]['is_mayor']);
        $this->assertFalse($roster[$founder->id]['is_mayor']);
        $this->getJson($outer.'/selection')->assertOk()->assertJsonPath('mayor_name', '二人目');
    }

    public function test_founding_transfer_checks_land_succession_and_cooldown_as_one_operation(): void
    {
        // 周囲6マスを変えずに開村予定地まで接続する。
        $this->connectTransferVillages('882e60eaa1fffff', self::RING_A[0]);
        (require database_path('migrations/2026_12_05_070000_add_village_transfer_state_to_users.php'))->up();
        $this->freezeSecond();
        $this->prepareLand();
        $owner = User::create(['name' => '開村者']);
        $home = '/api/villages/882e60eaa1fffff';
        $this->actingAs($owner)->postJson($home.'/join')->assertOk();
        $this->postJson('/api/characters', ['name' => '若葉', 'specialty' => 1])->assertOk();
        // 実リクエスト同様、初回入村後の所属で村情報を取得する。
        $this->actingAs($owner->refresh());
        $url = '/api/villages/'.self::CENTER_A;
        $this->getJson($url)->assertOk()->assertJsonPath('can_found', true)->assertJsonPath('can_join', false);
        $quote = $this->getJson($url.'/transfer')->assertOk()->assertJsonCount(3, 'bonus_terrains')->json();
        $quote['reference'] = (string) \Illuminate\Support\Str::uuid();
        // 書き換え・後任不正・隣接地の変更では、旧村も7マスも元の状態を保つ。
        $this->postJson($url.'/transfer', array_diff_key($quote, ['founding_version' => true]))->assertUnprocessable();
        $this->postJson($url.'/transfer', $quote + ['successor_id' => $owner->id])->assertUnprocessable();
        $land = DB::table('villages')->where('hex_id', self::RING_A[0]);
        $land->update(['terrain_code' => 'river']);
        $this->postJson($url.'/transfer', $quote)->assertConflict();
        $this->assertSame(8, $owner->fresh()->village_id);
        $this->assertNull($land->value('center_village_id'));
        $land->update(['terrain_code' => 'plain']);
        $newId = DB::table('villages')->where('hex_id', self::CENTER_A)->value('id');
        $this->postJson($url.'/transfer', $quote)->assertOk()->assertJsonPath('user.village_id', $newId)
            ->assertJsonPath('characters.0.village_id', 8)->assertJsonPath('user.village_naming_pending', true);
        $this->assertSame(7, DB::table('villages')->where('center_village_id', $newId)->count());
        $this->assertDatabaseHas('villages', ['id' => $newId, 'mayor_user_id' => $owner->id]);
        $this->assertNotNull(DB::table('villages')->where('id', 8)->value('disbands_at'));
        $this->postJson($url.'/transfer', $quote)->assertOk();
        $this->getJson($home.'/transfer')->assertConflict();
        $this->getJson('/api/villages/'.self::CENTER_B)->assertOk()->assertJsonPath('can_found', false);
    }

    public function test_transfer_does_not_join_a_village_founded_by_someone_else_after_preview(): void
    {
        $this->connectTransferVillages('882e60eaa1fffff', self::RING_A[0]);
        (require database_path('migrations/2026_12_05_070000_add_village_transfer_state_to_users.php'))->up();
        $this->prepareLand();
        $owner = User::create(['name' => '移籍予定者']);
        $this->actingAs($owner)->postJson('/api/villages/882e60eaa1fffff/join')->assertOk();
        $url = '/api/villages/'.self::CENTER_A;
        $quote = $this->getJson($url.'/transfer')->assertOk()->json() + ['reference' => (string) \Illuminate\Support\Str::uuid()];
        $other = User::create(['name' => '別の開村者']);
        $this->actingAs($other)->postJson($url.'/found', ['version' => $quote['founding_version']])->assertOk();
        // 移籍の種類が変わったら、既存村に入る確認を取り直すまで所属と待機期間は変えない。
        $this->actingAs($owner->refresh())->postJson($url.'/transfer', $quote)->assertConflict();
        $this->assertSame(8, $owner->fresh()->village_id);
        $this->assertNull($owner->fresh()->village_transfer_available_at);
        $next = $this->getJson($url.'/transfer')->assertOk()->assertJsonMissingPath('founding_version')->json();
        $this->postJson($url.'/transfer', $next + ['reference' => (string) \Illuminate\Support\Str::uuid()])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('mayor_user_id', $other->id)->assertJsonPath('residents_count', 2);
    }

    public function test_founding_rechecks_neighbor_eligibility_and_terrain_changes_after_preview(): void
    {
        $this->prepareLand();
        $url = '/api/villages/'.self::CENTER_A;
        $this->getJson($url.'/selection')->assertUnauthorized();
        $this->postJson($url.'/found')->assertUnauthorized();
        $this->actingAs(User::create(['name' => '旅人']));
        $version = $this->getJson($url.'/selection')->assertOk()->json('version');
        $this->postJson($url.'/found')->assertUnprocessable();
        $center = DB::table('villages')->where('hex_id', self::CENTER_A);
        $center->update(['is_developable' => false]);
        $this->getJson(self::MAP)->assertJsonPath('0.can_found', false);
        $this->postJson($url.'/found', compact('version'))->assertUnprocessable();
        $center->update(['is_developable' => null]);
        $land = DB::table('villages')->where('hex_id', self::RING_A[1]);
        foreach (['shrine', 'temple'] as $code) {
            $land->update(['terrain_code' => $code]);
            $this->getJson(self::MAP)->assertJsonPath('0.can_found', false);
            $this->postJson($url.'/found', compact('version'))->assertUnprocessable();
        }
        // 改名した緑地も従来のコードのまま開村プレビューに表示する。
        $land->update(['terrain_code' => 'park']);
        $this->getJson(self::MAP)->assertJsonPath('0.can_found', true);
        $this->getJson($url.'/selection')->assertOk()->assertJsonFragment(['code' => 'park', 'name' => '緑地']);
        // 周囲の2マスが川でも可。地形の変更前に確認したボーナスのまま確定はできない。
        $land->update(['terrain_code' => 'river']);
        DB::table('villages')->where('hex_id', self::RING_A[0])->update(['terrain_code' => 'river']);
        $this->getJson(self::MAP)->assertJsonPath('0.can_found', true);
        $this->postJson($url.'/found', compact('version'))->assertConflict();
        $version = $this->getJson($url.'/selection')->assertOk()
            ->assertJsonFragment(['code' => 'river', 'count' => 2, 'percent' => 10])->json('version');
        $land->update(['is_territory_eligible' => false]);
        $this->getJson(self::MAP)->assertJsonPath('0.can_found', false);
        $this->postJson($url.'/found', compact('version'))->assertUnprocessable();
        $land->update(['is_territory_eligible' => null]);
        DB::table('village_neighbors')->where(['hex_id' => self::CENTER_A, 'neighbor_hex_id' => self::RING_A[0]])->delete();
        $this->getJson(self::MAP)->assertJsonPath('0.can_found', false);
        $this->postJson($url.'/found', compact('version'))->assertUnprocessable();
        $this->assertNull($center->value('center_village_id'));
    }

    public function test_lakes_and_cemeteries_can_contribute_to_the_outer_ring_but_are_not_centers_by_default(): void
    {
        $this->prepareLand();
        $this->actingAs($founder = User::create(['name' => '湖畔の村長']));
        $url = '/api/villages/'.self::CENTER_A;
        $version = $this->getJson($url.'/selection')->assertOk()->json('version');

        // 湖は固定禁止の6地形と異なり、川と同じく中心不可・周囲可をマスが継承する。
        // 墓地も同じ初期設定を継承し、中心として指定しても開村できない。
        $center = DB::table('villages')->where('hex_id', self::CENTER_A);
        foreach (['lake', 'cemetery'] as $code) {
            $catalog = json_decode(file_get_contents(database_path("data/2026_12_22_{$code}_terrain.json")), true, flags: JSON_THROW_ON_ERROR);
            DB::table('terrains')->insert(['code' => $code] + array_intersect_key($catalog[$code]['terrain'],
                array_flip(['name', 'can_pass', 'is_developable', 'is_territory_eligible'])));
            $center->update(['terrain_code' => $code]);
            $this->getJson(self::MAP)->assertOk()->assertJsonPath('0.can_found', false);
            $this->postJson($url.'/found', compact('version'))->assertUnprocessable();
        }

        // 周囲に湖が2マスならプレビューも確定後も10%。1マスだけ編入不可に上書きすると開村できない。
        // 残りに墓地が1マスある場合は、湖のボーナスとは独立して5%が付く。
        $center->update(['terrain_code' => 'farmland']);
        DB::table('villages')->whereIn('hex_id', array_slice(self::RING_A, 0, 2))->update(['terrain_code' => 'lake']);
        DB::table('villages')->where('hex_id', self::RING_A[2])->update(['terrain_code' => 'cemetery']);
        $outer = DB::table('villages')->where('hex_id', self::RING_A[0]);
        $outer->update(['is_territory_eligible' => false]);
        $this->getJson(self::MAP)->assertOk()->assertJsonPath('0.can_found', false);
        $outer->update(['is_territory_eligible' => null]);
        $this->getJson(self::MAP)->assertOk()->assertJsonPath('0.can_found', true);
        $version = $this->getJson($url.'/selection')->assertOk()
            ->assertJsonFragment(['code' => 'lake', 'name' => '湖', 'count' => 2, 'percent' => 10])
            ->assertJsonFragment(['code' => 'cemetery', 'name' => '墓地', 'count' => 1, 'percent' => 5])->json('version');
        $this->postJson($url.'/found', compact('version'))->assertOk();
        $villageId = $founder->fresh()->village_id;
        $this->assertSame(10, VillageTerritory::bonusPercent($villageId, 'lake'));
        $this->assertSame(5, VillageTerritory::bonusPercent($villageId, 'cemetery'));
    }

    public function test_fixed_terrains_block_founding_and_stationing_despite_old_cell_overrides(): void
    {
        $this->prepareLand();
        $this->actingAs(User::create(['name' => '開村希望']));
        $url = '/api/villages/'.self::CENTER_A;
        $version = $this->getJson($url.'/selection')->assertOk()->json('version');
        $center = DB::table('villages')->where('hex_id', self::CENTER_A);
        $outer = DB::table('villages')->where('hex_id', self::RING_A[0]);
        // 地形追加時に固定対象への登録漏れがあれば検出する。旧マスで両方「可」だった場合を再現。
        $terrains = json_decode(file_get_contents(database_path('data/2026_12_22_fantasy_terrains.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertEqualsCanonicalizing(array_keys($terrains), Terrain::NO_SETTLEMENT);
        foreach ($terrains as $code => $data) {
            DB::table('terrains')->insert(['code' => $code, 'name' => $data['terrain']['name'],
                'is_developable' => false, 'is_territory_eligible' => false]);
            $override = ['terrain_code' => $code, 'is_developable' => true, 'is_territory_eligible' => true];
            $center->update($override);
            $this->getJson(self::MAP)->assertOk()->assertJsonPath('0.can_found', false);
            $this->postJson($url.'/found', compact('version'))->assertUnprocessable();
            $center->update(['terrain_code' => 'farmland']);
            $outer->update($override);
            $this->getJson(self::MAP)->assertOk()->assertJsonPath('0.can_found', false);
            $this->postJson($url.'/found', compact('version'))->assertUnprocessable();
            $cell = Village::where('hex_id', self::RING_A[0])->firstOrFail();
            $this->assertTrue($cell->can_pass);
            $this->assertFalse($cell->allowsStationing());
            $this->assertNotContains($cell->hex_id, (new VillageTravelRoutes)->destinations(self::CENTER_A, false, false));
            $outer->update(['terrain_code' => 'plain']);
        }
        $this->getJson(self::MAP)->assertOk()->assertJsonPath('0.can_found', true);
    }

    public function test_fixed_terrain_edits_clear_free_cell_overrides_and_protect_existing_villages(): void
    {
        config(['settings.username' => 'test-admin', 'settings.password' => 'test-password']);
        $this->withBasicAuth('test-admin', 'test-password');
        DB::table('prefectures')->insert(['id' => 27, 'name' => '大阪府']);
        DB::table('terrains')->insert(['code' => 'cave', 'name' => '洞窟', 'is_developable' => false, 'is_territory_eligible' => false]);
        DB::table('villages')->whereIn('id', [8, 9])->update(['center_village_id' => 8,
            'is_developable' => true, 'is_territory_eligible' => true, 'can_pass' => false]);
        $url = '/settings/api/villages';
        $payload = ['mode' => 'save', 'prefecture_id' => 27, 'terrain_code' => 'cave'];
        // 無人でも確保中の中心・周囲には上書きがあっても変更不可。
        foreach (['882e60eaa1fffff', '882e60eaa3fffff'] as $hex) {
            $payload['villages'] = [['hex_id' => $hex, 'latitude' => 34.72, 'longitude' => 135.52]];
            $this->postJson($url, $payload)->assertConflict();
            $this->assertDatabaseHas('villages', ['hex_id' => $hex, 'terrain_code' => 'plain']);
        }
        // 未開村になった後でも、他の村の妖精が駐屯している間は変更させない。
        DB::table('villages')->where('id', 9)->update(['center_village_id' => null]);
        $user = User::create(['name' => '旅人']);
        DB::table('users')->where('id', $user->id)->update(['village_id' => 8]);
        DB::table('characters')->insert(['user_id' => $user->id, 'village_id' => 9, 'name' => '若葉', 'slot' => 1, 'specialty' => 1]);
        $this->postJson($url, $payload)->assertConflict();
        DB::table('characters')->where('user_id', $user->id)->update(['village_id' => 8]);
        $this->postJson($url, $payload)->assertOk()->assertJsonFragment(['terrain_code' => 'cave',
            'is_developable' => false, 'is_territory_eligible' => false, 'can_pass' => true]);
        $this->assertDatabaseHas('villages', ['id' => 9, 'terrain_code' => 'cave',
            'is_developable' => null, 'is_territory_eligible' => null, 'can_pass' => null]);
        foreach (['is_developable', 'is_territory_eligible'] as $field) {
            $this->patchJson("{$url}/882e60eaa3fffff/developability", [$field => true])->assertConflict();
        }
        $this->patchJson('/settings/api/terrains/cave/territory', [
            'is_territory_eligible' => true, 'expected_is_territory_eligible' => false,
        ])->assertConflict();
    }

    public function test_overlapping_previews_cannot_claim_the_same_outer_cell_twice(): void
    {
        $this->prepareLand();
        $first = User::create(['name' => '先発']);
        $second = User::create(['name' => '後発']);
        $a = '/api/villages/'.self::CENTER_A;
        $b = '/api/villages/'.self::CENTER_B;
        // 両方の確認画面が開いた後、先に確定した村の領域を保護し、二人目には何も残さない。
        $one = $this->actingAs($first)->getJson($a.'/selection')->assertOk()->json('version');
        $two = $this->actingAs($second)->getJson($b.'/selection')->assertOk()->json('version');
        $this->actingAs($first)->postJson($a.'/found', ['version' => $one])->assertOk();
        $this->actingAs($second)->postJson($b.'/found', ['version' => $two])->assertConflict();
        $this->postJson($a.'/found', ['version' => $one])->assertConflict();
        $this->assertNull($second->fresh()->village_id);
        $this->assertDatabaseHas('villages', ['hex_id' => self::CENTER_B, 'center_village_id' => null, 'mayor_user_id' => null]);
        $this->assertSame(1, DB::table('villages')->whereIn('hex_id', self::RING_B)->whereNotNull('center_village_id')->count());
    }

    public function test_simultaneous_foundings_with_one_shared_outer_cell_only_claim_the_winning_seven_cells(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('同時開村の検証にはpcntlを使用します。');
        }

        // 両者が開村できる同じ時点で地形構成を確認し、確定のPOSTだけを競合させる。
        $this->prepareLand();
        $requests = [];
        foreach ([self::CENTER_A => '東の開拓者', self::CENTER_B => '西の開拓者'] as $hex => $name) {
            $user = User::create(['name' => $name]);
            $version = $this->actingAs($user)->getJson('/api/villages/'.$hex.'/selection')->assertOk()->json('version');
            $requests[$hex] = [$user->id, $version];
        }

        // 同時命名テストと同様、SQLiteは共有できる一時ファイル、MySQLはテスト専用ソケットで接続する。
        $file = null;
        if (DB::connection()->getDriverName() === 'sqlite') {
            $file = tempnam(sys_get_temp_dir(), 'hivee-founding-');
            DB::statement('VACUUM INTO ?', [$file]);
            config(['database.connections.sqlite.database' => $file, 'database.connections.sqlite.transaction_mode' => 'IMMEDIATE']);
        }
        DB::purge();
        $workers = [];
        try {
            foreach ($requests as $hex => [$id, $version]) {
                [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
                $pid = pcntl_fork();
                if ($pid === 0) {
                    fclose($parent);
                    // 先に作った子の親側ソケットを継承すると、中断したテストで相互に終了待ちになる。
                    foreach ($workers as [, $inherited]) {
                        fclose($inherited);
                    }
                    try {
                        $this->actingAs(User::findOrFail($id));
                        // それぞれが独立した接続で本人を読み込んでから同時に確定する。
                        fwrite($child, '1');
                        if (fread($child, 1) !== '1') {
                            exit(1);
                        }
                        $response = $this->postJson('/api/villages/'.$hex.'/found', ['version' => $version]);
                        fwrite($child, (string) $response->status());
                        exit(0);
                    } catch (\Throwable $e) {
                        fwrite(STDERR, $e->getMessage());
                        exit(1);
                    }
                }
                $this->assertGreaterThan(0, $pid);
                fclose($child);
                $workers[$hex] = [$pid, $parent];
            }
            foreach ($workers as [, $pipe]) {
                $this->assertSame('1', fread($pipe, 1));
            }
            foreach ($workers as [, $pipe]) {
                fwrite($pipe, '1');
            }
            $results = [];
            foreach ($workers as $hex => [$pid, $pipe]) {
                $results[$hex] = (int) stream_get_contents($pipe);
                fclose($pipe);
                pcntl_waitpid($pid, $status);
                unset($workers[$hex]);
                $this->assertTrue(pcntl_wifexited($status));
                $this->assertSame(0, pcntl_wexitstatus($status));
            }

            $this->assertEqualsCanonicalizing([200, 409], array_values($results));
            $winner = array_search(200, $results, true);
            $loser = array_search(409, $results, true);
            $home = DB::table('villages')->where('hex_id', $winner)->first();
            $this->assertSame($requests[$winner][0], (int) $home->mayor_user_id);
            $this->assertSame((int) $home->id, User::findOrFail($requests[$winner][0])->village_id);
            $this->assertNull(User::findOrFail($requests[$loser][0])->village_id);
            // 勝った村だけで7マス全部を占有し、敗れた村の残り6マスは空き地のままにする。
            $ring = $winner === self::CENTER_A ? self::RING_A : self::RING_B;
            $this->assertEqualsCanonicalizing([$winner, ...$ring],
                DB::table('villages')->where('center_village_id', $home->id)->pluck('hex_id')->all());
            $this->assertDatabaseHas('villages', ['hex_id' => $loser, 'mayor_user_id' => null, 'founded_at' => null]);
            $this->assertSame(6, DB::table('villages')->whereNull('center_village_id')->count());
        } finally {
            // 接続失敗など準備段階で打ち切った場合も、待機を解除してから一時DBを片付ける。
            foreach ($workers as [$pid, $pipe]) {
                fclose($pipe);
                pcntl_waitpid($pid, $status);
            }
            DB::disconnect();
            if ($file !== null) {
                unlink($file);
            }
        }
    }
}

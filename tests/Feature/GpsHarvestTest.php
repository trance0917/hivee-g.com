<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\GpsCellResolver;
use App\Services\WarehouseStock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\WorldFixture;
use Tests\TestCase;

final class GpsHarvestTest extends TestCase
{
    use WorldFixture { setUp as prepareWorld; }

    private const URL = '/api/world/gps-harvest';
    private const PREVIEW = self::URL.'/preview';
    private const HOME = '882e6105edfffff';
    private const AWAY = '882e61053bfffff';
    private const OUTSIDE = '882e610533fffff';
    private const POSITIONS = [
        self::HOME => [34.699549, 135.486715],
        self::AWAY => [34.699211, 135.495454],
        self::OUTSIDE => [34.706346, 135.491094],
    ];

    private string $location = self::AWAY;

    protected function setUp(): void
    {
        // 遠征の並列試験に使うMySQLには接続せず、インメモリのテスト用DBだけで検証する。
        if (getenv('EXPEDITION_TEST_SOCKET')) {
            $this->markTestSkipped('GPS収穫はSQLiteのメモリ内で検証します。');
        }
        $this->prepareWorld();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::table('villages')->where('id', 1)->update(['hex_id' => self::HOME]);
        DB::table('villages')->where('id', 2)->update(['hex_id' => self::AWAY, 'is_developable' => false]);

        // 外部のH3変換だけを差し替える。7枠とも米の地形で通常品の倉庫数を確定的に検査する。
        $resolver = $this->mock(GpsCellResolver::class);
        foreach (self::POSITIONS as $hex => $coordinates) {
            $resolver->shouldReceive('resolve')->with(...$coordinates)->andReturn($hex);
        }
    }

    private function position(): array
    {
        [$latitude, $longitude] = self::POSITIONS[$this->location];

        return ['latitude' => $latitude, 'longitude' => $longitude, 'accuracy' => 15, 'measured_at' => now()->getTimestampMs()];
    }

    private function claim(): array
    {
        return $this->position() + ['hex_id' => $this->location, 'request_id' => (string) Str::uuid()];
    }

    private function item(string $code): int
    {
        return (int) DB::table('items')->where('code', $code)->value('id');
    }

    private function placeVillageRewards(): void
    {
        // 同じ村に別々の限定品を確定配置し、妖精用の候補や残数がGPSに混ざらないことを検証する。
        foreach (['special' => 'twig_bow', 'gps' => 'leaf_sickle'] as $source => $code) {
            DB::table("village_{$source}_drop_tables")->insert([
                'village_id' => 2, 'normal_rate_bps' => 0, 'rare_rate_bps' => 10000,
            ]);
            DB::table("village_{$source}_drop_items")->insert([
                'village_id' => 2, 'item_id' => $this->item($code), 'rarity' => 'rare',
                'initial_quantity' => 1, 'remaining_quantity' => 1,
            ]);
        }
    }

    public function test_guest_cannot_preview_read_or_claim(): void
    {
        auth()->forgetGuards();
        $this->getJson(self::URL)->assertUnauthorized();
        $this->postJson(self::PREVIEW, $this->position())->assertUnauthorized();
        $this->postJson(self::URL, $this->claim())->assertUnauthorized();
    }

    public function test_first_village_is_required_before_reading_previewing_or_collecting(): void
    {
        // プロフィール設定済みでも、村選択中は測位や収穫を開始しない。
        $owner = User::findOrFail(2);
        $owner->forceFill(['village_id' => null])->save();
        $this->actingAs($owner);
        $this->getJson(self::URL)->assertConflict()->assertJsonPath('message', '先に所属村を選んでください。');
        $this->postJson(self::PREVIEW, $this->position())->assertConflict();
        $this->postJson(self::URL, $this->claim())->assertConflict();
        $this->assertDatabaseCount('gps_harvest_states', 0);
        $this->assertDatabaseCount('user_hunting_masteries', 0);
        $this->assertDatabaseCount('user_items', 0);

        // 入村が済めば妖精未所持でも、開発不可の狩場で現地収穫できる。
        $owner->forceFill(['village_id' => 1])->save();
        $this->getJson(self::URL)->assertOk()->assertJsonPath('next_available_at', null);
        $this->postJson(self::PREVIEW, $this->position())->assertOk();
        $this->postJson(self::URL, $this->claim())->assertOk()->assertJsonPath('last_result.tree_gain_bps', 30);
    }

    public function test_collect_rechecks_membership_under_lock_before_granting_rewards(): void
    {
        // リクエストの認証後に所属が解除されても、古いユーザー情報で確定しない。
        $this->placeVillageRewards();
        $this->postJson(self::PREVIEW, $this->position())->assertOk();
        DB::table('users')->where('id', 1)->update(['village_id' => null]);
        $this->postJson(self::URL, $this->claim())->assertConflict()->assertJsonPath('message', '先に所属村を選んでください。');
        $this->assertDatabaseCount('gps_harvest_states', 0);
        $this->assertDatabaseCount('user_items', 0);
        $this->assertDatabaseHas('village_gps_drop_items', ['remaining_quantity' => 1]);
    }

    public function test_treasure_moves_only_once_when_a_gps_receipt_is_retried(): void
    {
        // 2候補なら必ず反対側に移り、再送では現在地や抽選結果が変化しない。
        app(\App\Services\TreasureChests::class)->save(null, [
            'name'=>'森の箱', 'enabled'=>1, 'quantity'=>3, 'item_id'=>$this->item('twin_harvest_bell'),
            'cells'=>[self::HOME,self::AWAY],
        ]);
        DB::table('treasure_chests')->update(['village_id'=>2]);
        $request = $this->claim();
        foreach ([1,2] as $attempt) {
            $this->postJson(self::URL, $request)->assertOk()->assertJsonPath('last_result.rewards.1.treasure','森の箱');
        }
        $this->assertDatabaseCount('treasure_finds',1);
        $this->assertDatabaseHas('treasure_chests',['village_id'=>1,'generation'=>2]);
        $this->assertDatabaseHas('user_items',['item_id'=>$this->item('twin_harvest_bell'),'quantity'=>3]);
    }

    public function test_status_checks_do_not_use_the_limit_for_confirming_a_harvest(): void
    {
        // 15回の照会で確定用の制限に達しないことと、画面に渡す通常品の確率を確認する。
        for ($i = 0; $i < 15; $i++) {
            $this->getJson(self::URL)->assertOk()->assertJsonPath('drop_rates', [
                'normal' => 70, 'rare' => 23, 'super_rare' => 6, 'epic' => 1,
            ]);
        }
        $this->postJson(self::PREVIEW, $this->position())->assertOk();
        $this->postJson(self::URL, $this->claim())->assertOk()->assertJsonCount(1, 'last_result.rewards');
    }

    public function test_preview_uses_the_home_territory_for_the_measured_terrain_and_preserves_base_rates(): void
    {
        // 所属村中心は平地でも0%。別の村の平地で収穫しても、所属村の周辺2マスから10%を得る。
        $this->postJson(self::PREVIEW, $this->position())->assertOk()->assertJsonPath('terrain_bonus_percent', 0);
        DB::table('villages')->insert([
            ['id' => 3, 'center_village_id' => 1, 'hex_id' => 'south', 'name' => '南', 'terrain_code' => 'plain'],
            ['id' => 4, 'center_village_id' => 1, 'hex_id' => 'north', 'name' => '北', 'terrain_code' => 'plain'],
        ]);
        $this->postJson(self::PREVIEW, $this->position())->assertOk()
            ->assertJsonPath('terrain_bonus_percent', 10)
            ->assertJsonPath('drop_rates', ['normal' => 67, 'rare' => 25.3, 'super_rare' => 6.6, 'epic' => 1.1]);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('drop_rates.normal', 70);

        // 確定時も同じ補正を使う。上限に達する配分にして抽選結果を固定する。
        config(['gps-harvest.drop_rates' => ['normal' => 5, 'rare' => 95, 'super_rare' => 0, 'epic' => 0]]);
        $this->postJson(self::URL, $this->claim())->assertOk()->assertJsonPath('last_result.rewards.0.rarity', 'rare');
    }

    public function test_stale_viewer_cannot_claim_for_another_signed_in_user(): void
    {
        // 画面を開いた本人と現在のセッションが違う場合、位置情報や前回の収穫結果を混ぜない。
        $this->withHeader('X-World-User-Id', '2');
        $this->getJson(self::URL)->assertConflict();
        $this->postJson(self::PREVIEW, $this->position())->assertConflict();
        $this->postJson(self::URL, $this->claim())->assertConflict();
        $this->assertDatabaseCount('gps_harvest_states', 0);
        $this->assertDatabaseCount('user_hunting_masteries', 0);
    }

    public function test_invalid_positions_cannot_start_the_cooldown_or_grant_rewards(): void
    {
        // 測位誤差・時刻・範囲外の座標は、プレビューと収穫確定のどちらでも拒否する。
        foreach ([
            ['accuracy' => 0], ['accuracy' => 101], ['latitude' => 91], ['longitude' => -181],
            ['measured_at' => now()->getTimestampMs() - 61000], ['measured_at' => now()->getTimestampMs() + 31000],
        ] as $invalid) {
            $this->postJson(self::PREVIEW, $invalid + $this->position())->assertUnprocessable();
            $this->postJson(self::URL, $invalid + $this->claim())->assertUnprocessable();
        }
        $this->postJson(self::URL, ['request_id' => 'invalid'] + $this->claim())->assertUnprocessable();
        $this->assertDatabaseCount('user_items', 0);
        $this->assertDatabaseCount('user_hunting_masteries', 0);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('next_available_at', null);
    }

    public function test_changing_cells_and_unregistered_or_incomplete_cells_do_not_consume_a_turn(): void
    {
        $this->postJson(self::PREVIEW, $this->position())->assertOk()->assertJsonPath('hex_id', self::AWAY);
        // 旅先のプレビューを開いた後、確定前に別のマスに移った場合は収穫を見送る。
        $this->location = self::HOME;
        $this->postJson(self::URL, ['hex_id' => self::AWAY] + $this->claim())->assertUnprocessable();
        $this->location = self::OUTSIDE;
        $this->postJson(self::PREVIEW, $this->position())->assertUnprocessable();
        $this->postJson(self::URL, $this->claim())->assertUnprocessable();
        $this->location = self::AWAY;
        DB::table('terrain_harvest_items')->where('rarity', 'epic')->delete();
        $this->postJson(self::URL, $this->claim())->assertUnprocessable();
        $this->getJson(self::URL)->assertOk()->assertJsonPath('next_available_at', null);
        $this->assertDatabaseCount('user_items', 0);
        $this->assertDatabaseCount('user_hunting_masteries', 0);
    }

    public function test_gps_grants_one_base_item_and_increases_shared_masteries_and_collection(): void
    {
        // 入村不可でも収穫できる。通常品の確率は妖精の系統やレベルに依存しない。
        config(['gps-harvest.drop_rates' => ['normal' => 0, 'rare' => 0, 'super_rare' => 0, 'epic' => 100]]);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('last_result', null);
        $this->postJson(self::PREVIEW, $this->position())->assertOk()
            ->assertJsonPath('name', '旅先')->assertJsonPath('terrain_name', '平地')
            ->assertJsonPath('personal_bps', 0)->assertJsonPath('tree_bps', 0)
            ->assertJsonPath('warehouse_full', false)->assertJsonCount(0, 'special_items');
        $this->assertDatabaseCount('user_hunting_masteries', 0);
        $this->postJson(self::URL, $this->claim())->assertOk()
            ->assertJsonPath('last_result.personal_gain_bps', 120)->assertJsonPath('last_result.tree_gain_bps', 30)
            ->assertJsonCount(1, 'last_result.rewards')->assertJsonPath('last_result.rewards.0.code', 'rice')
            ->assertJsonPath('last_result.rewards.0.quantity', 1)->assertJsonPath('last_result.rewards.0.rarity', 'epic')
            ->assertJsonPath('last_result.rewards.0.is_new', true);
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'item_id' => $this->item('rice'), 'quantity' => 1]);
        $this->assertDatabaseHas('user_harvest_collection', ['user_id' => 1, 'item_id' => $this->item('rice'), 'harvested_quantity' => 1]);
        $this->assertDatabaseHas('user_hunting_masteries', ['user_id' => 1, 'target_id' => 2, 'mastery_bps' => 120,
            'harvest_count' => 1, 'gps_harvest_count' => 1]);
        $this->assertDatabaseHas('village_hunting_masteries', ['home_id' => 1, 'target_id' => 2, 'mastery_bps' => 30]);
        $this->assertDatabaseHas('village_mastery_contributions', ['home_id' => 1, 'user_id' => 1, 'contribution_bps' => 30]);
        $this->assertDatabaseHas('characters', ['id' => 1, 'village_id' => 1, 'exp' => 0]);
        $this->assertDatabaseCount('character_items', 0);
    }

    public function test_max_masteries_allow_four_rewards_and_consume_only_gps_stock(): void
    {
        // 既存の妖精の熟練度が100%なら基本1＋個人1＋精霊樹1。村独自枠はさらに1回だけ。
        $this->placeVillageRewards();
        DB::table('user_hunting_masteries')->insert(['user_id' => 1, 'target_id' => 2, 'mastery_bps' => 10000, 'harvest_count' => 150]);
        DB::table('village_hunting_masteries')->insert(['home_id' => 1, 'target_id' => 2, 'mastery_bps' => 10000]);
        $this->postJson(self::PREVIEW, $this->position())->assertOk()->assertJsonCount(1, 'special_items')
            ->assertJsonPath('special_items.0.code', 'leaf_sickle')->assertJsonPath('special_items.0.rarity', 'rare');
        $result = $this->postJson(self::URL, $this->claim())->assertOk()
            ->assertJsonPath('last_result.personal_gain_bps', 0)->assertJsonPath('last_result.tree_gain_bps', 0)
            ->assertJsonCount(4, 'last_result.rewards')->json('last_result.rewards');
        // 通常枠と村独自枠も含め、個人と精霊樹がそれぞれ1回だけ追加されたことを確認する。
        $this->assertSame([null, 'personal', 'tree', null], array_column($result, 'mastery_bonus'));
        $this->assertSame('leaf_sickle', collect($result)->where('village_bonus', true)->sole()['code']);
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'item_id' => $this->item('rice'), 'quantity' => 3]);
        $this->assertDatabaseHas('equipment_instances', ['user_id' => 1, 'item_id' => $this->item('leaf_sickle'), 'carrier_id' => null]);
        $this->assertDatabaseHas('village_gps_drop_items', ['remaining_quantity' => 0]);
        $this->assertDatabaseHas('village_special_drop_items', ['remaining_quantity' => 1]);
        $this->assertDatabaseHas('user_hunting_masteries', ['harvest_count' => 151, 'gps_harvest_count' => 1, 'mastery_bps' => 10000]);
        $this->assertDatabaseCount('village_mastery_contributions', 0);
        $this->getJson('/api/world/harvest-collection')->assertOk()->assertJsonPath('village.0.code', 'leaf_sickle');
    }

    public function test_retry_is_idempotent_and_the_five_minute_cooldown_follows_the_user(): void
    {
        $this->freezeSecond();
        $claim = $this->claim();
        $result = $this->postJson(self::URL, $claim)->assertOk()->json();
        $this->assertSame(now()->timestamp + 300, Carbon::parse($result['next_available_at'])->timestamp);
        $this->assertSame(now()->timestamp + 10800, Carbon::parse($result['cell_available_at'])->timestamp);
        // 受取直後に通信が切れ、同じ受付番号を測位の有効期限後に再送しても、再付与も待機時間の延長もしない。
        $this->travel(61)->seconds();
        $this->postJson(self::URL, $claim)->assertOk()->assertJsonPath('last_result', $result['last_result'])
            ->assertJsonPath('next_available_at', $result['next_available_at']);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('last_result', $result['last_result']);
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'quantity' => 1]);
        $this->assertDatabaseHas('user_hunting_masteries', ['user_id' => 1, 'harvest_count' => 1]);
        $this->assertDatabaseHas('village_mastery_contributions', ['user_id' => 1, 'contribution_bps' => 30]);

        // マスを変えても制限は継続し、別ユーザー（妖精未所持）の収穫は妨げない。
        $this->location = self::HOME;
        $this->travel(300 - 61 - 1)->seconds();
        $this->postJson(self::URL, $this->claim())->assertConflict();
        $this->actingAs(User::findOrFail(2));
        $this->getJson(self::URL)->assertOk()->assertJsonPath('last_result', null);
        $this->postJson(self::URL, $this->claim())->assertOk();
        $this->actingAs(User::findOrFail(1));
        $this->travel(1)->seconds();
        $this->postJson(self::URL, $this->claim())->assertOk();
        $this->assertDatabaseHas('user_hunting_masteries', ['user_id' => 1, 'target_id' => 1, 'harvest_count' => 1]);
    }

    public function test_returning_to_a_cell_keeps_its_own_deadline_and_prunes_only_expired_cells(): void
    {
        // A→B→A。Aの解禁はBの収穫で延長されず、Aを再収穫してもBの期限は消えない。
        $this->freezeSecond();
        $a = $this->postJson(self::URL, $this->claim())->assertOk()->json('cell_available_at');
        $this->travel(300)->seconds();
        $this->location = self::HOME;
        $this->postJson(self::PREVIEW, $this->position())->assertOk()
            ->assertJsonPath('next_available_at', null)->assertJsonPath('cell_available_at', null);
        $b = $this->postJson(self::URL, $this->claim())->assertOk()->json('cell_available_at');
        $this->assertSame(300, Carbon::parse($b)->timestamp - Carbon::parse($a)->timestamp);
        $this->location = self::AWAY;
        $this->postJson(self::PREVIEW, $this->position())->assertOk()->assertJsonPath('cell_available_at', $a);
        $this->travel(10500 - 1)->seconds();
        $this->postJson(self::URL, $this->claim())->assertConflict();
        $this->travel(1)->seconds();
        $this->postJson(self::URL, $this->claim())->assertOk();
        $this->location = self::HOME;
        $this->postJson(self::PREVIEW, $this->position())->assertOk()->assertJsonPath('cell_available_at', $b);
        $this->travel(300)->seconds();
        $this->postJson(self::URL, $this->claim())->assertOk();
        $this->travel(10800)->seconds();
        $this->postJson(self::URL, $this->claim())->assertOk();
        $cells = json_decode(DB::table('gps_harvest_states')->value('cell_cooldowns'), true);
        $this->assertSame([self::HOME], array_keys($cells));
    }

    public function test_new_global_wait_can_outlast_an_old_cell_wait(): void
    {
        // 2時間59分後に別マスを収穫すると、元のマスが3時間経過しても残り4分は待つ。
        $this->freezeSecond();
        $this->postJson(self::URL, $this->claim())->assertOk();
        $this->travel(179)->minutes();
        $this->location = self::HOME;
        $next = $this->postJson(self::URL, $this->claim())->assertOk()->json('next_available_at');
        $this->location = self::AWAY;
        $this->travel(1)->minutes();
        $this->postJson(self::PREVIEW, $this->position())->assertOk()
            ->assertJsonPath('cell_available_at', null)->assertJsonPath('next_available_at', $next);
        $this->postJson(self::URL, $this->claim())->assertConflict();
        $this->travel(4)->minutes();
        $this->postJson(self::URL, $this->claim())->assertOk();
    }

    public function test_pre_migration_receipt_keeps_its_original_wait_until_next_success(): void
    {
        // 旧データから収穫先を特定することはできない。1回目の成功から新しい5分制に移る。
        $this->freezeSecond();
        DB::table('gps_harvest_states')->insert(['user_id' => 1, 'request_id' => Str::uuid()->toString(),
            'harvested_at' => now()->subMinutes(179), 'result' => '{}']);
        $this->postJson(self::URL, $this->claim())->assertConflict();
        $this->travel(60)->seconds();
        $this->postJson(self::URL, $this->claim())->assertOk()->assertJsonPath('next_available_at', now()->addMinutes(5)->toISOString());
    }

    public function test_full_warehouse_preserves_stock_and_wait_time_until_space_is_available(): void
    {
        $this->placeVillageRewards();
        WarehouseStock::change(1, $this->item('rice'), WarehouseStock::capacity(1));
        $this->postJson(self::PREVIEW, $this->position())->assertOk()->assertJsonPath('warehouse_full', true);
        $this->postJson(self::URL, $this->claim())->assertConflict();
        $this->assertDatabaseHas('village_gps_drop_items', ['remaining_quantity' => 1]);
        $this->assertDatabaseCount('user_hunting_masteries', 0);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('next_available_at', null);
        // 開始時に空きが1個あれば、村独自品も含めてすべて受領する。
        WarehouseStock::change(1, $this->item('rice'), -1);
        $this->postJson(self::URL, $this->claim())->assertOk();
        $this->assertSame(WarehouseStock::capacity(1) + 1, WarehouseStock::used(1));
    }

    public function test_failed_receipt_rolls_back_rewards_stock_masteries_and_cooldown(): void
    {
        $this->placeVillageRewards();
        // 最後の受取記録だけを失敗させ、倉庫、図鑑、村への貢献も同時に元に戻ることを確認する。
        DB::statement("CREATE TRIGGER refuse_gps_receipt BEFORE INSERT ON gps_harvest_states BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->postJson(self::URL, $this->claim())->assertInternalServerError();
        foreach (['user_items', 'equipment_instances', 'user_harvest_collection', 'user_hunting_masteries',
            'village_hunting_masteries', 'village_mastery_contributions', 'gps_harvest_states'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseHas('village_gps_drop_items', ['remaining_quantity' => 1]);
    }
}

<?php

namespace Tests\Feature;

use App\Events\ChatRoomsChanged;
use App\Models\User;
use App\Models\HarvestExpedition;
use App\Models\Notification;
use App\Mails\WorldNotificationMail;
use App\Models\EquipmentInstance;
use App\Services\HuntingMastery;
use App\Services\WarehouseStock;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CharacterHarvestTest extends TestCase
{
    private const URL = '/api/villages/home/expeditions';

    // 討伐との排他も同じ遠征用データで確認する。
    use \Tests\Concerns\WorldFixture;

    public function test_fairy_first_destinations_respect_one_way_edges_and_terminal_harvest_cells(): void
    {
        DB::table('villages')->insert([
            // 海は狩場、孤島と片道村は開村済みの中心とする。
            ['id'=>3, 'name'=>'海', 'hex_id'=>'sea', 'terrain_code'=>'plain', 'can_pass'=>false, 'center_village_id'=>null],
            ['id'=>4, 'name'=>'孤島', 'hex_id'=>'island', 'terrain_code'=>'plain', 'can_pass'=>true, 'center_village_id'=>4],
            ['id'=>5, 'name'=>'片道村', 'hex_id'=>'oneway', 'terrain_code'=>'plain', 'can_pass'=>true, 'center_village_id'=>5],
        ]);
        DB::table('village_neighbors')->insert([
            ['hex_id'=>'away','neighbor_hex_id'=>'sea'], ['hex_id'=>'sea','neighbor_hex_id'=>'away'],
            ['hex_id'=>'sea','neighbor_hex_id'=>'island'], ['hex_id'=>'island','neighbor_hex_id'=>'sea'],
            ['hex_id'=>'home','neighbor_hex_id'=>'oneway'],
        ]);
        $url = '/api/characters/1/destinations?mode=';
        // 空き地と周囲マスも駐屯候補。開発不可にしても収穫候補からは外さない。
        DB::table('villages')->where('hex_id','away')->update(['center_village_id'=>null]);
        DB::table('villages')->where('hex_id','oneway')->update(['center_village_id'=>1]);
        $this->assertEqualsCanonicalizing(['away','home','sea'], $this->getJson($url.'harvest')->assertOk()->json('hexes'));
        $this->assertEqualsCanonicalizing(['away','oneway'], $this->getJson($url.'station')->assertOk()->json('hexes'));
        DB::table('villages')->where('hex_id','away')->update(['is_developable'=>false]);
        // 選択可能なマスと一緒に、現在の装備を含む範囲も返す。
        $this->getJson($url.'station')->assertOk()->assertExactJson(['hexes'=>['oneway'], 'range'=>3]);
        $this->assertContains('away', $this->getJson($url.'harvest')->assertOk()->json('hexes'));
        DB::table('characters')->where('id',1)->update(['destination_village_id'=>2]);
        $this->getJson($url.'station')->assertConflict();
        $this->actingAs(User::findOrFail(2))->getJson($url.'harvest')->assertNotFound();
    }

    private function item(string $code): int
    {
        return (int) DB::table('items')->where('code', $code)->value('id');
    }

    public function test_hunting_range_is_checked_by_destination_options_and_booking(): void
    {
        // Lv1は3マス、Lv2は4マス。当該妖精だけを対象に確認する。
        $away = $this->fourCellsAway();
        $url = '/api/villages/'.$away.'/expeditions';
        $destinations = '/api/characters/1/destinations?mode=harvest';
        $this->assertNotContains($away, $this->getJson($destinations)->assertOk()->json('hexes'));
        $this->getJson($url)->assertOk()->assertJsonPath('out_of_range.0.distance', 4)->assertJsonPath('out_of_range.0.range', 3);
        $this->postJson($url, $this->booking())->assertUnprocessable();
        DB::table('characters')->where('id', 1)->update(['level' => 2]);
        $this->assertContains($away, $this->getJson($destinations)->assertOk()->json('hexes'));
        $this->postJson($url, $this->booking())->assertOk();
    }

    public function test_range_uses_level_breakpoints_and_equipment_per_activity(): void
    {
        $range = \App\Services\FairyRange::class;
        foreach ([1=>[3,3], 2=>[4,4], 3=>[5,6], 5=>[8,8], 15=>[20,22], 50=>[62,68]] as $level => [$station,$hunt]) {
            $this->assertSame($station, $range::limit($level, collect(), false));
            $this->assertSame($hunt, $range::limit($level, collect(), true));
        }
        $effects = collect([['stat_code'=>'hunting_range', 'operation'=>'add', 'value'=>3],
            ['stat_code'=>'station_range', 'operation'=>'add', 'value'=>2]]);
        $this->assertSame(5, $range::limit(1, $effects, false));
        $this->assertSame(6, $range::limit(1, $effects, true));
        // 同じ妖精でも精霊樹Lv5・10で狩場だけが伸びる。
        foreach ([4=>6, 5=>7, 9=>7, 10=>8] as $treeLevel => $expected) {
            $this->assertSame(5, $range::limit(1, $effects, false, $treeLevel));
            $this->assertSame($expected, $range::limit(1, $effects, true, $treeLevel));
        }
    }

    public function test_station_hopping_cannot_extend_home_radius_but_hunting_can_reach_past_it(): void
    {
        // 所属村→3マス地点に駐屯済み。隣の4マス地点は狩場にできるが、中継して駐屯できない。
        $away = $this->fourCellsAway();
        $base = '882e600aebfffff';
        DB::table('villages')->insert(['id'=>3, 'name'=>'中継地', 'hex_id'=>$base, 'terrain_code'=>'plain']);
        DB::table('village_neighbors')->insert([
            ['hex_id'=>$base, 'neighbor_hex_id'=>$away], ['hex_id'=>$away, 'neighbor_hex_id'=>$base],
        ]);
        DB::table('characters')->where('id', 1)->update(['village_id'=>3]);
        $url = '/api/villages/'.$away.'/travel';
        $select = '/api/characters/1/destinations?mode=';
        $this->assertNotContains($away, $this->getJson($select.'station')->assertOk()->json('hexes'));
        $this->assertContains($away, $this->getJson($select.'harvest')->assertOk()->json('hexes'));
        $row = collect($this->getJson($url)->assertOk()->json('characters'))->firstWhere('id', 1);
        $this->assertSame(1, $row['distance']);
        $this->assertSame(4, $row['home_distance']);
        $this->assertStringContainsString('所属村', $row['unavailable']);
        $this->postJson($url.'/1', ['origin_id'=>3, 'seconds'=>$row['seconds']])->assertUnprocessable();
        DB::table('characters')->where('id', 1)->update(['level'=>2]);
        $this->assertContains($away, $this->getJson($select.'station')->assertOk()->json('hexes'));
        $allowed = collect($this->getJson($url)->assertOk()->json('characters'))->firstWhere('id', 1);
        $this->assertNull($allowed['unavailable']);
    }

    public function test_level_24_fairy_can_station_at_30_but_not_31_cells_from_home(): void
    {
        // Lv24の上限は2＋24＋4。29マス目から移動しても所属村の半径は30のまま。
        $this->fourCellsAway();
        $base = '882e60ccadfffff';
        $edge = '882e60cddbfffff';
        $outside = '882e60cdd9fffff';
        foreach ([$base, $edge, $outside] as $index => $hex) {
            DB::table('villages')->insert(['id'=>3+$index, 'name'=>'境界'.$index, 'hex_id'=>$hex, 'terrain_code'=>'plain']);
        }
        DB::table('village_neighbors')->insert([
            ['hex_id'=>$base, 'neighbor_hex_id'=>$edge], ['hex_id'=>$edge, 'neighbor_hex_id'=>$outside],
        ]);
        DB::table('characters')->where('id', 1)->update(['level'=>24, 'village_id'=>3]);
        $this->getJson('/api/characters/1/destinations?mode=station')->assertOk()
            ->assertJsonPath('range', 30)->assertJsonPath('hexes', [$edge]);
        $this->getJson('/api/villages/'.$edge.'/travel')->assertOk()
            ->assertJsonPath('characters.0.home_distance', 30)->assertJsonPath('characters.0.unavailable', null);
        $this->getJson('/api/villages/'.$outside.'/travel')->assertOk()
            ->assertJsonPath('characters.0.home_distance', 31)->assertJsonPath('characters.0.distance', 2);
    }

    public function test_home_tree_expands_harvest_from_another_station_and_not_stationing(): void
    {
        // 所属村と別の駐屯地。駐屯先の高いLvは加算しない。
        $away = $this->fourCellsAway();
        DB::table('villages')->insert(['id'=>3, 'name'=>'所属村', 'hex_id'=>'882e600aa9fffff', 'terrain_code'=>'plain', 'level'=>4, 'center_village_id'=>3]);
        DB::table('villages')->where('id', 1)->update(['level'=>50]);
        DB::table('users')->where('id', 1)->update(['village_id'=>3]);
        $this->actingAs(User::findOrFail(1));
        $select = '/api/characters/1/destinations?mode=';
        $this->getJson($select.'harvest')->assertOk()->assertJsonPath('range', 3);
        DB::table('villages')->where('id', 3)->update(['level'=>5]);
        $this->actingAs(User::findOrFail(1));
        $this->getJson($select.'station')->assertOk()->assertJsonPath('range', 3);
        $this->assertContains($away, $this->getJson($select.'harvest')->assertOk()->assertJsonPath('range', 4)->json('hexes'));
        $url = '/api/villages/'.$away.'/expeditions';
        $this->getJson($url)->assertOk()->assertJsonPath('fairies.0.range', 4);
        $this->postJson($url, $this->booking())->assertOk();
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

    public function test_outbound_and_return_use_the_mastery_of_the_entered_cell_at_booking(): void
    {
        // 往路は地形5＋個人10＋所属村5、復路は理解度だけで上限に達する。
        DB::table('terrains')->where('code', 'plain')->update(['movement_cost' => 10, 'harvest_seconds' => 45]);
        DB::table('characters')->where('id', 1)->update(['specialty' => 2]);
        DB::table('villages')->insert(['id' => 3, 'center_village_id' => 1, 'hex_id' => 'outer', 'name' => '南', 'terrain_code' => 'plain']);
        DB::table('user_hunting_masteries')->insert([
            ['user_id' => 1, 'target_id' => 2, 'mastery_bps' => 1000],
            ['user_id' => 1, 'target_id' => 1, 'mastery_bps' => 9000],
        ]);
        DB::table('village_hunting_masteries')->insert([
            ['home_id' => 1, 'target_id' => 2, 'mastery_bps' => 500],
            ['home_id' => 1, 'target_id' => 1, 'mastery_bps' => 9000],
        ]);
        $this->getJson('/api/villages/away?with_hunting_mastery=1')->assertOk()
            ->assertJsonPath('travel_bonus', ['terrain_percent' => 5, 'reduction_bps' => 2000]);
        $this->getJson('/api/villages/home?with_hunting_mastery=1')->assertOk()->assertJsonPath('travel_bonus.reduction_bps', 8000);
        $url = '/api/villages/away/expeditions';
        $this->getJson($url)->assertOk()->assertJsonPath('fairies.0.out', 80)->assertJsonPath('fairies.0.back', 20);
        $id = $this->postJson($url, $this->booking())->assertOk()->json('id');
        $trip = HarvestExpedition::findOrFail($id);
        $this->assertSame(80, $trip->harvest_at->timestamp - $trip->next_at->timestamp);
        DB::table('user_hunting_masteries')->update(['mastery_bps' => 0]);
        DB::table('village_hunting_masteries')->update(['mastery_bps' => 0]);
        $this->travelTo($trip->next_at);
        $this->getJson('/api/expeditions')->assertOk()->assertJsonMissingPath('trips.0.members.0.route.back.segments')
            ->assertJsonPath('trips.0.members.0.route.out.offsets', [1]);
        $this->travelTo($trip->harvest_at);
        $this->clock();
        $this->assertSame(45 + 20, $trip->members()->sole()->returns_at->timestamp - $trip->harvest_at->timestamp);
    }

    public function test_speed_cannot_reduce_a_mastered_cell_below_twenty_percent(): void
    {
        // 装備の速度＋25%で、最初の100秒は20秒を維持し、次の100秒だけ80秒になる。
        $timed = \App\Services\ExpeditionRules::timeLeg(['segments' => [[1000, 2000], [1000, 10000]]], 1, 25);
        $this->assertSame(100, $timed['seconds']);
        $this->assertEquals([0.2, 1], $timed['offsets']);
    }

    public function test_hunter_grade_changes_the_estimate_and_booked_journey_but_not_the_gathering_rate(): void
    {
        // 片道120秒。Lv11の速度補正5%と狩猟10%で105秒。申告値を予約に使わせない。
        DB::table('terrains')->where('code', 'plain')->update(['movement_cost' => 12]);
        DB::table('characters')->where('id', 1)->update(['level' => 11, 'specialty' => 1]);
        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('fairies.0.specialty_bonus_percent', 10)
            ->assertJsonPath('fairies.0.hunting_bonus_percent', 10)
            ->assertJsonPath('fairies.0.gathering_bonus_percent', 0)
            ->assertJsonPath('fairies.0.drop_rates.epic', 0.7)
            ->assertJsonPath('fairies.0.out', 105)->assertJsonPath('fairies.0.back', 105);
        $id = $this->postJson(self::URL, $this->booking() + ['hunting_bonus_percent' => 75])->assertOk()->json('id');
        $trip = HarvestExpedition::findOrFail($id);
        $this->assertSame(105, $trip->harvest_at->timestamp - $trip->next_at->timestamp);
        $this->travelTo($trip->harvest_at);
        $this->clock();
        $this->assertSame(105, $trip->members()->sole()->returns_at->timestamp - $trip->harvest_at->timestamp);
    }

    public function test_join_preview_applies_three_gatherer_grades_and_the_candidates_own_terrain(): void
    {
        // 共通のLv50で速度＋24.5%。地形短縮は主催0%、参加者10%を区別する。
        DB::table('terrains')->where('code', 'plain')->update(['movement_cost' => 10]);
        // 主催の所属村には地形補正なし。参加者の所属村だけ、行き先と同じ地形が2マス。
        DB::table('users')->where('id', 1)->update(['village_id' => 2]);
        // DBを直接更新したので、認証済みのモデルも移籍後の状態にする。
        $this->actingAs(User::findOrFail(1));
        foreach ([3, 4] as $cell) {
            DB::table('villages')->insert(['id' => $cell, 'center_village_id' => 1, 'hex_id' => 'outer'.$cell,
                'name' => '周囲'.$cell, 'terrain_code' => 'plain']);
        }
        DB::table('characters')->where('id', 1)->update(['level' => 50, 'specialty' => 2]);
        foreach ([2, 3] as $id) {
            DB::table('characters')->insert(['id' => $id, 'user_id' => 2, 'village_id' => 1, 'level' => 50, 'specialty' => 2]);
        }
        $url = '/api/villages/away/expeditions';
        $this->getJson($url)->assertOk()->assertJsonPath('terrain_bonus_percent', 0)
            ->assertJsonPath('fairies.0.out', 81)->assertJsonPath('fairies.0.back', 81)
            ->assertJsonPath('fairies.0.drop_rates.epic', 1.3625);
        $trip = $this->postJson($url, $this->booking(mode: 'group'))->assertOk()->json('id');
        $this->actingAs(User::findOrFail(2))->postJson("/api/expeditions/$trip/members", $this->booking(2))->assertOk();
        $this->getJson($url.'?join='.$trip)->assertOk()
            ->assertJsonPath('terrain_name', '平地')->assertJsonPath('terrain_bonus_percent', 10)
            ->assertJsonPath('fairies.0.out', 73)->assertJsonPath('fairies.0.back', 73)
            ->assertJsonPath('fairies.0.id', 3)->assertJsonPath('fairies.0.specialty_bonus_percent', 25)
            ->assertJsonPath('fairies.0.hunting_bonus_percent', 0)
            ->assertJsonPath('fairies.0.gathering_bonus_percent', 75)
            ->assertJsonPath('fairies.0.drop_rates.epic', 2.09825);
    }

    public function test_cancelling_at_a_disbanded_station_returns_the_fairy_and_releases_supplies(): void
    {
        // 出発待ち中に駐屯先がなくなっても、予約の取り消しで鈴や妖精を失わない。
        DB::table('characters')->where('id', 1)->update(['village_id' => 2]);
        $bell = $this->item('midnight_harvest_bells');
        WarehouseStock::change(1, $bell, 1);
        $id = $this->postJson(self::URL, $this->booking(1, 'midnight_harvest_bells', 'group'))->assertOk()->json('id');
        DB::table('characters')->where('id', 1)->update(['station_lost' => true]);
        $this->deleteJson("/api/expeditions/$id/members/1")->assertNoContent();
        $this->assertDatabaseHas('characters', ['id' => 1, 'village_id' => 1, 'station_lost' => false, 'harvest_expedition_id' => null]);
        $this->assertDatabaseHas('user_items', ['item_id' => $bell, 'reserved_quantity' => 0, 'quantity' => 1]);
    }

    public function test_disbanded_station_returns_to_current_home_and_unloads_once(): void
    {
        // 収穫予約中はまだ駐屯中。実際の出発と帰着にだけ広場の同期が必要。
        Event::fake([ChatRoomsChanged::class]);
        $id = $this->postJson('/api/villages/away/expeditions', $this->booking())->assertOk()->json('id');
        Event::assertNotDispatched(ChatRoomsChanged::class);
        $trip = HarvestExpedition::findOrFail($id);
        $this->travelTo($trip->next_at);
        $this->clock();
        Event::assertDispatchedTimes(ChatRoomsChanged::class, 1);
        // 同じマスに別の村ができていても、その村に貢献や荷物を渡さない。
        DB::table('users')->where('id', 1)->update(['village_id' => 2]);
        DB::table('characters')->where('id', 1)->update(['station_lost' => true]);
        $trip->members()->update(['home_id' => null]);
        $this->travel(1)->day();
        $this->clock();
        $this->clock();
        Event::assertDispatchedTimes(ChatRoomsChanged::class, 2);
        $this->assertDatabaseHas('characters', ['id' => 1, 'village_id' => 2, 'station_lost' => false, 'harvest_expedition_id' => null]);
        $this->assertDatabaseCount('village_mastery_contributions', 0);
        $this->assertDatabaseCount('character_exp_awards', 1);
        $this->assertTrue($trip->members()->sole()->unloaded_at_return);
        $this->assertDatabaseCount('character_items', 0);
    }

    public function test_remote_harvest_uses_the_members_home_at_departure_for_the_terrain_bonus(): void
    {
        // 目的地と同じ平地を出発時の所属村だけに配置。補正後はレア100%で抽選結果がぶれない。
        DB::table('villages')->insert(['id' => 3, 'center_village_id' => 1, 'hex_id' => 'south', 'name' => '南', 'terrain_code' => 'plain']);
        config([
            'harvest.drop_rates.epic' => ['base' => 0, 'per_level' => 0],
            'harvest.drop_rates.normal_only_bps' => 0,
            'harvest.drop_rates.base_weights' => ['normal' => 4, 'rare' => 96, 'super_rare' => 0],
        ]);
        $id = $this->postJson('/api/villages/away/expeditions', $this->booking())->assertOk()->json('id');
        $trip = HarvestExpedition::findOrFail($id);
        $this->travelTo($trip->next_at);
        $this->clock();
        DB::table('users')->where('id', 1)->update(['village_id' => 2]);
        $this->travelTo($trip->refresh()->harvest_at);
        $this->clock();
        $member = $trip->members()->sole();
        $this->assertSame(1, $member->home_id);
        $this->assertSame('rare', $member->rewards[0]['rarity']);
    }

    public function test_shop_and_expedition_supplies_share_item_grades_including_reserved_supplies(): void
    {
        $grades = ['twin_harvest_bell' => 'normal', 'golden_harvest_bells' => 'rare', 'midnight_harvest_bells' => 'super_rare',
            'leafdew_nectar' => 'normal', 'moonlight_nectar' => 'rare', 'starcrown_nectar' => 'super_rare'];
        foreach (array_keys($grades) as $code) {
            WarehouseStock::change(1, $this->item($code), 1);
        }
        $catalog = app(\App\Services\ShopCatalog::class)->products();
        $stock = collect($this->getJson(self::URL)->assertOk()->json('inventory'))->keyBy('code');
        foreach ($grades as $code => $rarity) {
            $this->assertSame($rarity, $catalog[$code]['rarity']);
            $this->assertSame($rarity, $stock[$code]['rarity']);
        }
        $this->postJson(self::URL, $this->booking(supply: 'starcrown_nectar'))->assertOk();
        $this->getJson('/api/expeditions')->assertOk()
            ->assertJsonPath('trips.0.members.0.supplies.0.rarity', 'super_rare');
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

    public function test_fairy_details_only_show_her_bag_and_preserve_individual_carried_equipment(): void
    {
        // 初期データと同じ所有者・妖精専用の画像URLで、保存名を独立の項目には含めない。
        DB::table('characters')->where('id', 1)->update(['avatar' => 'face.png']);
        $url = '/api/characters/1/details';
        $this->getJson($url)->assertOk()->assertJsonPath('name', 'こはく')->assertJsonPath('garrison', '所属村')
            ->assertJsonPath('avatar_url', asset('storage/users/1/characters/1/face.png'))->assertJsonMissingPath('avatar')
            ->assertJsonPath('bag.capacity', 100)->assertJsonPath('bag.weight', 0)->assertJsonCount(0, 'bag.items');
        $rice = $this->item('rice');
        $bow = $this->item('twig_bow');
        $itemWeight = DB::table('items')->where('id', $bow)->value('unit_weight');
        WarehouseStock::change(1, $rice, 100);
        DB::table('character_items')->insert(['character_id' => 1, 'item_id' => $rice, 'quantity' => 12]);
        EquipmentInstance::grant(1, $bow, 2, 1);
        EquipmentInstance::grant(1, $bow, 2);
        $this->putJson('/api/characters/1/weapons', ['previous_item_id' => null, 'previous_instance_id' => null,
            'item_id' => $bow, 'instance_id' => EquipmentInstance::stored(1)->value('id')])->assertNoContent();
        $items = $this->getJson($url)->assertOk()->assertJsonPath('bag.weight', 120 + 2 * $itemWeight)
            ->assertJsonPath('bag.full', true)->assertJsonCount(3, 'bag.items')->json('bag.items');
        $stacks = collect($items)->whereNull('instance_id');
        $this->assertSame(12, $stacks->sole()['quantity']);
        $copies = collect($items)->whereNotNull('instance_id');
        $this->assertEquals([1, 1], $copies->pluck('quantity')->values()->all());
        $this->assertCount(2, $copies->pluck('instance_id')->unique());
        // 装備の上限補正＋10は、レベルに応じた基本容量に適用する。
        DB::table('characters')->where('id', 1)->update(['level' => 2]);
        $this->getJson($url)->assertOk()->assertJsonPath('bag.capacity', 113);
        DB::table('characters')->where('id', 1)->update(['level' => 30]);
        $this->getJson($url)->assertOk()->assertJsonPath('bag.capacity', 197)->assertJsonPath('bag.full', false);
        DB::table('characters')->insert(['id' => 2, 'user_id' => 1, 'village_id' => 2]);
        $this->getJson('/api/characters/2/details')->assertOk()->assertJsonPath('garrison', '旅先')->assertJsonCount(0, 'bag.items');
        $this->actingAs(User::findOrFail(2))->getJson($url)->assertNotFound();
    }

    public function test_eagle_collects_only_stationed_cargo_once(): void
    {
        (require database_path('migrations/2026_12_08_120000_register_basket_eagle.php'))->up();
        $eagle = $this->item('basket_eagle');
        $rice = $this->item('rice');
        $url = '/api/characters/1/eagle-collection';
        $intent = ['reference' => (string) \Illuminate\Support\Str::uuid()];
        DB::table('characters')->where('id', 1)->update(['village_id' => 2]);
        DB::table('character_items')->insert(['character_id'=>1, 'item_id'=>$rice, 'quantity'=>3]);
        $this->postJson($url, $intent)->assertConflict();
        WarehouseStock::change(1, $eagle, 2);
        DB::table('characters')->where('id', 1)->update(['destination_village_id'=>1]);
        $this->postJson($url, $intent)->assertConflict();
        DB::table('characters')->where('id', 1)->update(['destination_village_id'=>null]);
        $this->postJson($url, $intent)->assertNoContent();
        $this->postJson($url, $intent)->assertNoContent();
        $this->postJson($url, ['reference'=>(string) \Illuminate\Support\Str::uuid()])->assertConflict();
        $this->assertDatabaseHas('user_items', ['user_id'=>1, 'item_id'=>$rice, 'quantity'=>3]);
        $this->assertDatabaseHas('user_items', ['user_id'=>1, 'item_id'=>$eagle, 'quantity'=>1]);
        $this->assertDatabaseCount('character_items', 0);
    }

    public function test_inventory_usage_only_tracks_the_owners_capacity_without_loading_item_details(): void
    {
        $url = '/api/inventory?usage_only=1&user_id=2';
        // クエリで指定した別ユーザーの所持品は、本人の使用数に含めない。
        WarehouseStock::change(2, $this->item('mugwort'), 1000000);
        WarehouseStock::change(1, $this->item('rice'), 200);
        $this->getJson($url)->assertOk()->assertExactJson(['used' => 200, 'capacity' => 200]);

        // 倉庫に届いた装備は1個ずつ数え、上限を超えても実数を返す。
        EquipmentInstance::grant(1, $this->item('twig_bow'), 1);
        $this->getJson($url)->assertOk()->assertExactJson(['used' => 201, 'capacity' => 200]);
        $this->getJson('/api/inventory')->assertOk()->assertJsonPath('used', 201)->assertJsonCount(2, 'items');
        WarehouseStock::change(1, $this->item('rice'), -2);
        $this->getJson($url)->assertOk()->assertExactJson(['used' => 199, 'capacity' => 200]);
    }

    public function test_inventory_keeps_copies_and_wearers_separate_and_stack_quantities_exact(): void
    {
        $this->getJson('/api/inventory')->assertOk()->assertJsonCount(0, 'items')->assertJsonPath('used', 0);
        // スタック品の数量はJavaScriptの安全な整数範囲を超えても文字列で保持する。
        WarehouseStock::change(1, $this->item('rice'), 9007199254740993);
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
            ->assertJsonPath('used', 9007199254740994)->assertJsonPath('items.0.quantity', '9007199254740993')
            ->assertJsonPath('items.1.wearer', null)->assertJsonPath('items.2.wearer', 'こはく');
        $this->putJson($url, array_replace($equip, ['previous_item_id' => $weapon,
            'previous_instance_id' => $second, 'instance_id' => $first]))->assertNoContent();
        $this->assertSame([$second], EquipmentInstance::stored(1)->pluck('id')->all());
    }

    public function test_discard_only_removes_available_stock_once_and_frees_the_correct_capacity(): void
    {
        $url = '/api/inventory/discards';
        $rice = $this->item('rice');
        WarehouseStock::change(1, $rice, 5);
        WarehouseStock::change(2, $rice, 8);
        DB::table('user_items')->where('user_id', 1)->update(['reserved_quantity' => 2]);
        $this->getJson('/api/inventory')->assertJsonPath('items.0.discardable_quantity', '3');
        $request = ['item_id' => $rice, 'quantity' => '3', 'reference' => (string) \Illuminate\Support\Str::uuid()];
        foreach ([0, -1, '1.5'] as $invalid) {
            $this->postJson($url, array_replace($request, ['quantity' => $invalid]))->assertUnprocessable();
        }
        $this->postJson($url, array_replace($request, ['quantity' => 4]))->assertConflict();
        $this->postJson($url, $request)->assertOk()->assertJsonPath('used', 2)->assertJsonPath('items.0.discardable_quantity', '0');
        $this->postJson($url, $request)->assertOk()->assertJsonPath('used', 2);
        $this->postJson($url, array_replace($request, ['quantity' => 1]))->assertConflict();
        $this->assertDatabaseCount('inventory_discards', 1);
        $this->assertDatabaseHas('user_items', ['user_id' => 2, 'item_id' => $rice, 'quantity' => 8]);
        DB::table('user_items')->where('user_id', 1)->update(['reserved_quantity' => 0]);
        $this->postJson($url, ['item_id' => $rice, 'quantity' => 2, 'reference' => (string) \Illuminate\Support\Str::uuid()])
            ->assertOk()->assertJsonCount(0, 'items')->assertJsonPath('used', 0);
    }

    public function test_items_protected_before_or_after_opening_inventory_cannot_be_discarded(): void
    {
        // ヨモギは画面を開く前から、米は画面を開いた後に管理者が廃棄不可にする。
        $mugwort = $this->item('mugwort');
        $rice = $this->item('rice');
        DB::table('items')->where('id', $mugwort)->update(['is_discardable' => false]);
        WarehouseStock::change(1, $mugwort, 100);
        WarehouseStock::change(1, $rice, 1);
        $this->getJson('/api/inventory')->assertJsonPath('items.0.discardable_quantity', '0')->assertJsonPath('items.1.discardable_quantity', '1');
        config(['settings.username' => 'admin', 'settings.password' => 'test']);
        $this->putJson("/settings/items/$rice/discardable", ['is_discardable' => 0])->assertUnauthorized();
        $this->withBasicAuth('admin', 'test')->put("/settings/items/$rice/discardable", ['is_discardable' => 0])->assertRedirect();
        foreach ([$rice, $mugwort] as $id) {
            $this->postJson('/api/inventory/discards', ['item_id' => $id, 'quantity' => 1, 'reference' => (string) \Illuminate\Support\Str::uuid()])
                ->assertUnprocessable();
        }
        $this->getJson('/api/inventory')->assertJsonPath('items.1.discardable_quantity', '0')->assertJsonPath('used', 101);
        $this->assertDatabaseCount('inventory_discards', 0);
    }

    public function test_discard_removes_only_the_selected_unequipped_owned_instance(): void
    {
        $bow = $this->item('twig_bow');
        EquipmentInstance::grant(1, $bow, 3);
        [$first, $second, $worn] = EquipmentInstance::stored(1)->orderBy('id')->pluck('id')->all();
        $this->putJson('/api/characters/1/weapons', ['previous_item_id' => null, 'previous_instance_id' => null,
            'item_id' => $bow, 'instance_id' => $worn])->assertNoContent();
        EquipmentInstance::grant(1, $bow, 1, 1);
        EquipmentInstance::grant(2, $bow, 1);
        $discard = fn ($id) => $this->postJson('/api/inventory/discards', [
            'item_id' => $bow, 'instance_id' => $id, 'quantity' => 1, 'reference' => (string) \Illuminate\Support\Str::uuid(),
        ]);
        $discard(null)->assertUnprocessable();
        foreach ([$worn, EquipmentInstance::stored(2)->value('id'), EquipmentInstance::where('carrier_id', 1)->value('id')] as $id) {
            $discard($id)->assertConflict();
        }
        $discard($second)->assertOk()->assertJsonPath('used', 1)->assertJsonPath('items.1.discardable_quantity', '0');
        $this->assertSame([$first], EquipmentInstance::stored(1)->pluck('id')->all());
        $this->assertDatabaseHas('inventory_discards', ['instance_id' => $second, 'quantity' => 1]);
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
            $t->timestamp('village_joined_at')->nullable();
        });
        (require database_path('migrations/2026_12_05_070000_add_village_transfer_state_to_users.php'))->up();
        (require database_path('migrations/2026_12_05_070001_register_village_transfer_reset_ticket.php'))->up();
        (require database_path('migrations/2026_12_06_233000_rename_warehouse_and_transfer_items.php'))->up();
        $this->assertDatabaseHas('items', ['id' => $this->item('warehouse_expansion_ticket'), 'name' => '蔵ひらきの鍵']);
        $this->assertDatabaseHas('items', ['id' => $this->item('village_transfer_reset_ticket'), 'name' => '村渡りの羽根']);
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
            $this->assertSame(110, \App\Services\WeaponEffects::count(\App\Services\WeaponEffects::active(\App\Models\Character::findOrFail(1)), 'bag_capacity', 100));
            $fairies = \App\Models\Character::whereKey(1)->get();
            app(\App\Services\CharacterBag::class)->appendMenuStatus($fairies);
            $this->assertSame(0, $fairies->first()->bag_weight);
            $this->assertSame(110, $fairies->first()->bag_capacity);
            $this->assertFalse($fairies->first()->relationLoaded('equippedItems'));
            $effects = \App\Services\WeaponEffects::active(\App\Models\Character::findOrFail(1));
            $this->assertSame($affinity === $specialty ? 2 : 1, \App\Services\WeaponEffects::count($effects, $stat, 1));
            $this->putJson($url, ['previous_item_id' => null, 'item_id' => null])->assertConflict();
            $this->putJson($url, ['previous_item_id' => $weapon, 'item_id' => null])->assertNoContent();
            $this->assertSame(100, \App\Services\WeaponEffects::count(\App\Services\WeaponEffects::active(\App\Models\Character::findOrFail(1)), 'bag_capacity', 100));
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
        $guide = '/api/world/harvest-collection';
        $this->getJson($guide)->assertOk()->assertJsonCount(0, 'village');
        $this->postJson('/api/villages/away/expeditions', $this->booking())->assertOk();
        $this->travel(90)->seconds(); $this->clock();
        DB::table('village_special_drop_items')->where('item_id', $weapon)->delete();
        $this->getJson($guide)->assertOk()->assertJsonPath('village.0.code', 'amber_sword')
            ->assertJsonPath('village.0.quantity', 1)->assertJsonCount(1, 'village');
        $carriedCopy = EquipmentInstance::where('carrier_id', 1)->where('item_id', $weapon)->sole()->id;
        $this->putJson($url, $change)->assertConflict();
        $this->postJson($unload)->assertConflict();
        $this->actingAs(User::findOrFail(2))->getJson($url)->assertNotFound();
        $this->getJson($guide.'?user_id=1')->assertOk()->assertJsonCount(0, 'village')->assertJsonMissingPath('terrain.0.name');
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
        $this->travel(config('harvest.solo_preparation_seconds'))->seconds(); $this->clock();
        $this->assertDatabaseCount('user_items',0);
        $this->assertDatabaseHas('harvest_expeditions',['state'=>'outbound']);
        $this->travel(10)->seconds(); $this->clock();
        $this->assertDatabaseCount('character_exp_awards',0);
        $this->getJson('/api/world/harvest-collection')->assertOk()->assertJsonMissingPath('terrain.0.code');
        $this->getJson('/api/expeditions')->assertOk()->assertJsonMissingPath('trips.0.members.0.rewards');
        $this->travel(10)->seconds(); $this->clock(); $this->clock();
        $this->assertDatabaseCount('character_exp_awards',1);
        $this->assertContains((int)DB::table('user_items')->sum('quantity'),[$count,$count+1]);
        $this->getJson('/api/world/harvest-collection')->assertOk()->assertJsonPath('terrain.0.code', 'rice')
            ->assertJsonPath('terrain.0.unit_weight', 10)->assertJsonPath('terrain.0.quantity', (int) DB::table('user_items')->sum('quantity'));
        $this->assertGreaterThanOrEqual(30*$count, DB::table('characters')->value('exp'));
        $this->assertNotEmpty($this->getJson('/api/expeditions')->json('trips.0.members.0.rewards'));
        $this->actingAs(User::findOrFail(2))->getJson('/api/expeditions')->assertJsonCount(0,'trips');
    }

    public function test_first_harvest_marks_only_the_first_copy_even_after_a_purchase_and_later_returns(): void
    {
        $rice = $this->item('rice');
        WarehouseStock::change(1, $rice, 1);
        $reward = ['item_id' => $rice, 'category' => 'harvest', 'quantity' => 2];
        $ids = [];
        for ($round = 0; $round < 2; $round++) {
            $id = $this->postJson(self::URL, $this->booking())->assertOk()->json('id');
            $ids[] = $id;
            $trip = HarvestExpedition::findOrFail($id);
            $this->travelTo($trip->harvest_at);
            $this->clock();
            $member = $trip->members()->sole();
            $member->update(['rewards' => [$reward, $reward]]);
            $this->travelTo($member->returns_at);
            $this->clock();
        }
        $this->getJson("/api/expeditions/{$ids[0]}/result")->assertOk()
            ->assertJsonPath('members.0.rewards.0.first_harvest', true)
            ->assertJsonMissingPath('members.0.rewards.1.first_harvest');
        $this->getJson("/api/expeditions/{$ids[1]}/result")->assertOk()
            ->assertJsonMissingPath('members.0.rewards.0.first_harvest')
            ->assertJsonMissingPath('members.0.rewards.1.first_harvest');
        $this->assertDatabaseHas('user_harvest_collection', ['user_id' => 1, 'item_id' => $rice, 'harvested_quantity' => 8]);
    }

    public function test_collection_backfill_combines_old_harvests_and_returns_once_and_keeps_warehouse_acquisitions_at_zero(): void
    {
        (require database_path('migrations/2026_12_05_020000_create_shop_transactions.php'))->up();
        // 注文と同じテスト用DBで期限・充当先も追う。
        (require database_path('migrations/2026_12_20_030000_add_shop_settlement.php'))->up();
        (require database_path('migrations/2026_12_07_080000_create_login_bonus_tables.php'))->up();
        $this->postJson(self::URL, $this->booking())->assertOk();
        $this->travel(95)->seconds();
        $this->clock();
        $rice = $this->item('rice');
        $current = DB::table('user_harvest_collection')->where('item_id', $rice)->value('harvested_quantity');
        $this->assertGreaterThan(0, $current);
        DB::table('character_harvests')->insert(['character_id' => 1, 'sequence' => 1, 'village_id' => 1, 'created_at' => now(),
            'rewards' => json_encode([['code' => 'rice', 'quantity' => 3, 'village_bonus' => true]])]);
        $bow = $this->item('twig_bow');
        EquipmentInstance::grant(1, $bow, 2);
        DB::table('user_harvest_collection')->delete();
        $backfill = require database_path('migrations/2026_12_08_010001_backfill_user_harvest_collection.php');
        $backfill->up();
        $backfill->up();
        $this->assertDatabaseHas('user_harvest_collection', ['user_id' => 1, 'item_id' => $rice, 'harvested_quantity' => $current + 3]);
        $this->assertDatabaseHas('user_harvest_collection', ['user_id' => 1, 'item_id' => $bow, 'harvested_quantity' => 0]);
        $this->getJson('/api/world/harvest-collection')->assertOk()->assertJsonCount(1, 'village')
            ->assertJsonPath('village.0.code', 'rice')->assertJsonPath('village.0.quantity', $current + 3);
    }

    public function test_terrain_stay_is_fixed_when_booked_and_separates_outbound_harvest_and_return(): void
    {
        config(['settings.username' => 'admin', 'settings.password' => 'test']);
        $this->withBasicAuth('admin', 'test')->withoutVite();
        $settings = '/settings/terrain-harvest';
        foreach ([[1, 1, 30], [1, 0, 60], [0, 0, 90]] as [$pass, $develop, $expected]) {
            $code = 'example'.$expected;
            DB::table('terrains')->insert(['code'=>$code, 'name'=>$code, 'can_pass'=>$pass, 'is_developable'=>$develop]);
            $this->assertSame($expected, \App\Models\Terrain::findOrFail($code)->harvest_seconds);
        }
        $this->get($settings)->assertOk()->assertSee('平地の滞在秒数');
        $this->put($settings.'/plain', ['expected_seconds'=>0, 'seconds'=>45])->assertRedirect($settings);
        $this->getJson(self::URL)->assertJsonPath('harvest_seconds', 45);
        $this->put($settings.'/plain', ['expected_seconds'=>0, 'seconds'=>60])->assertSessionHasErrors('seconds');
        $this->putJson($settings.'/plain', ['expected_seconds'=>45, 'seconds'=>-1])->assertUnprocessable();

        $remote = '/api/villages/away/expeditions';
        $id = $this->postJson($remote, $this->booking(1, null, 'group'))->assertOk()->json('id');
        $this->put($settings.'/plain', ['expected_seconds'=>45, 'seconds'=>5])->assertRedirect($settings);
        $this->getJson($remote.'?join='.$id)->assertJsonPath('harvest_seconds', 5);
        $this->getJson($remote)->assertJsonPath('harvest_seconds', 5);
        $this->travel(5)->minutes();
        $out = $this->getJson('/api/expeditions')->assertJsonPath('trips.0.state', 'outbound')->json('trips.0');
        $arrival = \Illuminate\Support\Carbon::parse($out['harvest_at']);
        $this->assertSame(45, strtotime($out['return_departure_at']) - $arrival->timestamp);
        $this->assertGreaterThan(strtotime($out['return_departure_at']), strtotime($out['return_at']));
        $this->travelTo($arrival);
        $this->getJson('/api/expeditions')->assertJsonPath('trips.0.state', 'harvesting')->assertJsonPath('trips.0.target', 'away')
            ->assertJsonPath('trips.0.next_at', $out['return_departure_at'])->assertJsonMissingPath('trips.0.members.0.rewards');
        $this->assertDatabaseCount('character_exp_awards', 0);
        $rewards = DB::table('harvest_expedition_members')->where('expedition_id', $id)->value('rewards');
        $this->assertNotNull($rewards);
        $this->travel(44)->seconds();
        $this->getJson("/api/expeditions/$id/state")->assertJsonPath('state', 'harvesting');
        $this->travel(1)->seconds();
        $this->getJson('/api/expeditions')->assertJsonPath('trips.0.state', 'returning')->assertJsonPath('trips.0.next_at', $out['return_at']);
        $this->assertSame($rewards, DB::table('harvest_expedition_members')->where('expedition_id', $id)->value('rewards'));
        $this->travelTo(\Illuminate\Support\Carbon::parse($out['return_at']));
        $this->clock(); $this->clock();
        $this->assertDatabaseHas('harvest_expeditions', ['id'=>$id, 'state'=>'done']);
        $this->assertDatabaseCount('character_exp_awards', 1);
    }

    public function test_solo_wait_is_configurable_and_busy_fairies_remain_visible_but_unavailable(): void
    {
        config(['harvest.solo_preparation_seconds' => 17]);
        DB::table('characters')->insert(['id' => 2, 'user_id' => 1, 'village_id' => 1]);
        $id = $this->postJson(self::URL, $this->booking())->assertOk()->json('id');
        $this->getJson(self::URL)->assertOk()->assertJsonPath('solo_preparation_seconds', 17)
            ->assertJsonCount(1, 'fairies')->assertJsonPath('fairies.0.id', 2)->assertJsonPath('fairies.0.steps', 0)
            ->assertJsonCount(1, 'busy_fairies')->assertJsonPath('busy_fairies.0.id', 1);
        $this->postJson(self::URL, $this->booking())->assertConflict();
        $this->travel(16)->seconds();
        $this->getJson("/api/expeditions/$id/state")->assertJsonPath('state', 'waiting');
        $this->travel(1)->seconds();
        $this->getJson("/api/expeditions/$id/state")->assertJsonPath('state', 'outbound');
        $this->actingAs(User::findOrFail(2))->getJson("/api/expeditions/$id/state")->assertNotFound();
    }

    public function test_result_is_read_once_per_owner_only_after_returning(): void
    {
        $url = '/api/villages/away/expeditions';
        DB::table('characters')->insert([
            ['id'=>2, 'user_id'=>2, 'village_id'=>1],
            ['id'=>3, 'user_id'=>1, 'village_id'=>1],
        ]);
        $id = $this->postJson($url, $this->booking(1, null, 'group'))->assertOk()->json('id');
        $read = "/api/expeditions/$id/result/read";
        $this->putJson($read)->assertNotFound();
        $this->postJson("/api/expeditions/$id/members", $this->booking(3))->assertOk();
        $this->actingAs(User::findOrFail(2))->postJson("/api/expeditions/$id/members", $this->booking(2))->assertOk();
        $this->travel(6)->minutes();
        $this->getJson('/api/expeditions')->assertJsonPath('unread_count', 1)->assertJsonPath('trips.0.unread', true);
        $this->actingAs(User::findOrFail(1))->getJson('/api/expeditions')->assertJsonPath('unread_count', 1);
        $this->assertSame(3, DB::table('harvest_expedition_members')->whereNull('result_read_at')->count());
        $this->putJson($read)->assertOk()->assertJsonPath('unread_count', 0);
        $seen = DB::table('harvest_expedition_members')->where('user_id', 1)->pluck('result_read_at')->all();
        $this->assertCount(2, $seen);
        $this->assertNotNull($seen[0]);
        $this->assertSame($seen[0], $seen[1]);
        $this->travel(2)->seconds();
        $this->putJson($read)->assertOk();
        $this->assertSame($seen, DB::table('harvest_expedition_members')->where('user_id', 1)->pluck('result_read_at')->all());
        $this->getJson('/api/expeditions')->assertJsonPath('trips.0.unread', false);
        $this->actingAs(User::findOrFail(2))->getJson('/api/expeditions')->assertJsonPath('unread_count', 1)
            ->assertJsonPath('trips.0.unread', true);
        DB::table('users')->insert(['id'=>3, 'name'=>'他の住民', 'village_id'=>1]);
        $this->actingAs(User::findOrFail(3))->putJson($read)->assertNotFound();
    }

    public function test_unread_results_older_than_the_first_page_remain_accessible(): void
    {
        $this->postJson(self::URL, $this->booking())->assertOk();
        $this->travel(90)->seconds();
        $this->clock();
        $first = \App\Models\HarvestExpedition::firstOrFail();
        // 同じ秒に複数隊が帰着した場合も、ページ境界で抜けや重複が起きない。
        for ($i = 0; $i < 20; $i++) {
            $copy = $first->replicate();
            $copy->save();
            $member = $first->members()->firstOrFail()->replicate();
            $member->reference = (string) \Illuminate\Support\Str::uuid();
            $copy->members()->save($member);
        }
        $latest = $this->getJson('/api/expeditions')->assertOk()->assertJsonCount(20, 'trips')
            ->assertJsonPath('unread_count', 21)->assertJsonPath('has_older_results', true)->json('trips');
        $cutoff = min(array_column($latest, 'id'));
        $this->getJson('/api/expeditions/results?before='.$cutoff)->assertOk()->assertJsonCount(1, 'trips')
            ->assertJsonPath('trips.0.id', $first->id)->assertJsonPath('trips.0.unread', true)->assertJsonPath('has_more', false);
        $this->putJson("/api/expeditions/$first->id/result/read")->assertJsonPath('unread_count', 20);
        $this->actingAs(User::findOrFail(2))->getJson('/api/expeditions/results?before='.$cutoff)->assertNotFound();
    }

    public function test_group_shared_nectar_full_departure_private_rewards_and_limited_priority(): void
    {
        $url = '/api/villages/away/expeditions';
        DB::table('characters')->insert([['id'=>2,'user_id'=>2,'village_id'=>1,'level'=>20],['id'=>3,'user_id'=>1,'village_id'=>1,'level'=>30]]);
        DB::table('villages')->where('id',2)->update(['can_pass'=>false]);
        WarehouseStock::change(1,$this->item('moonlight_nectar'),1);
        WarehouseStock::change(2,$this->item('leafdew_nectar'),1);
        WarehouseStock::change(1,$this->item('starcrown_nectar'),1);
        DB::table('village_special_drop_tables')->insert(['village_id'=>2,'normal_rate_bps'=>10000,'rare_rate_bps'=>0]);
        DB::table('village_special_drop_items')->insert(['village_id'=>2,'rarity'=>'normal','item_id'=>$this->item('rice'),'initial_quantity'=>1,'remaining_quantity'=>1,'weight'=>1]);
        $id = $this->postJson($url,$this->booking(1,'moonlight_nectar','group'))->assertOk()->json('id');
        $join = "/api/expeditions/$id/members";
        $this->actingAs(User::findOrFail(2))->getJson('/api/expeditions')->assertJsonPath('trips.0.recruiting',true);
        $this->getJson($url.'?join='.$id)->assertOk()->assertJsonCount(1,'fairies');
        $this->postJson($join,$this->booking(2,'leafdew_nectar'))->assertOk();
        $this->actingAs(User::findOrFail(1))->postJson($join,$this->booking(3,'starcrown_nectar'))->assertOk();
        $this->assertDatabaseHas('harvest_expeditions',['state'=>'outbound']);
        $this->deleteJson("/api/expeditions/$id/members/1")->assertConflict();
        $this->travel(6)->minutes(); $this->clock();
        $members=$this->getJson('/api/expeditions')->assertOk()->json('trips.0.members');
        $this->assertTrue(collect($members[0]['rewards'])->contains('village_bonus',true));
        $this->assertArrayNotHasKey('rewards',$members[1]);
        $this->assertFalse(collect($members[2]['rewards'])->contains('village_bonus',true));
        $base = collect($members[0]['rewards'])->sum(fn ($reward) =>
            $reward['quantity'] * \App\Services\ExpeditionRules::EXPERIENCE[$reward['rarity']]);
        // Lv1 receives +30% party, +20% level difference. Nectar uplift is 200% + 50% + 50%/3.
        $this->assertSame(intdiv($base * 11, 2), $members[0]['exp']);
        $this->assertDatabaseCount('character_exp_awards',3);
    }

    public static function lastArrivingGuests(): array
    {
        return ['二番目の妖精が最後に到着' => [2], '三番目の妖精が最後に到着' => [3]];
    }

    #[DataProvider('lastArrivingGuests')]
    public function test_full_party_departs_immediately_and_harvests_on_the_last_arrival(int $distantGuest): void
    {
        DB::table('villages')->insert(['id'=>3, 'name'=>'遠い村', 'hex_id'=>'far', 'terrain_code'=>'plain']);
        DB::table('village_neighbors')->insert([['hex_id'=>'far','neighbor_hex_id'=>'home'], ['hex_id'=>'home','neighbor_hex_id'=>'far']]);
        DB::table('terrains')->where('code','plain')->update(['harvest_seconds'=>30]);
        foreach ([2,3] as $fairy) {
            DB::table('characters')->insert(['id'=>$fairy,'user_id'=>1,'village_id'=>$fairy === $distantGuest ? 3 : 1]);
        }
        $id = $this->postJson('/api/villages/away/expeditions', $this->booking(mode:'group') + ['minutes'=>5])->assertOk()->json('id');
        $trip = \App\Models\HarvestExpedition::findOrFail($id);
        $advertised = $trip->harvest_at;
        $hostTravel = $advertised->timestamp - $trip->next_at->timestamp;
        $join = "/api/expeditions/$id/members";
        $this->postJson($join,$this->booking(2))->assertOk();
        $guestArrival = $trip->members()->where('character_id',2)->firstOrFail()->arrives_at;
        $this->assertSame('waiting',$trip->fresh()->state);

        $this->travel(3)->seconds();
        $intent = $this->booking(3);
        $this->postJson($join,$intent)->assertOk();
        $this->postJson($join,$intent)->assertOk();
        $trip->refresh();
        $members = $trip->members->keyBy('character_id');
        $this->assertSame('outbound',$trip->state);
        $this->assertSame(now()->timestamp,$trip->departed_at->timestamp);
        $this->assertSame(now()->timestamp,$members[1]->departed_at->timestamp);
        $this->assertSame(now()->timestamp + $hostTravel,$members[1]->arrives_at->timestamp);
        $this->assertTrue($guestArrival->eq($members[2]->arrives_at));
        $this->assertTrue($members[$distantGuest]->arrives_at->eq($trip->harvest_at));
        $this->assertTrue($trip->harvest_at->lt($advertised));
        $this->assertTrue($trip->next_at->eq($trip->harvest_at));

        $this->travelTo($trip->harvest_at->subSecond());
        $this->getJson('/api/expeditions')->assertOk()->assertJsonPath('trips.0.members.0.awaiting_host',true)
            ->assertJsonPath('trips.0.recruiting',false);
        $this->assertDatabaseCount('user_hunting_masteries',0);
        $this->travel(1)->second();
        $this->clock();
        $trip->refresh();
        $this->assertSame('harvesting',$trip->state);
        $this->assertSame(now()->timestamp + 30,$trip->next_at->timestamp);
        $this->assertDatabaseHas('user_hunting_masteries',['harvest_count'=>3]);
        $this->travel(29)->seconds();
        $this->clock();
        $this->assertSame('harvesting',$trip->fresh()->state);
        $this->travel(1)->second();
        $this->clock();
        $this->assertSame('returning',$trip->fresh()->state);
    }

    public function test_filling_the_last_seat_after_the_host_has_departed_keeps_existing_timings(): void
    {
        foreach ([2,3] as $fairy) {
            DB::table('characters')->insert(['id'=>$fairy,'user_id'=>1,'village_id'=>1,'level'=>30]);
        }
        $id = $this->postJson('/api/villages/away/expeditions', $this->booking(mode:'group') + ['minutes'=>1])->assertOk()->json('id');
        $join = "/api/expeditions/$id/members";
        $this->postJson($join,$this->booking(2))->assertOk();
        $this->travel(60)->seconds();
        $this->clock();
        $trip = \App\Models\HarvestExpedition::findOrFail($id);
        $host = $trip->members->firstWhere('host',true);
        $this->assertSame('outbound',$trip->state);
        $this->assertSame(now()->timestamp,$host->departed_at->timestamp);
        $this->travel(1)->second();
        $this->postJson($join,$this->booking(3))->assertOk();
        $this->assertTrue($host->fresh()->departed_at->eq($host->departed_at));
        $this->assertTrue($host->fresh()->arrives_at->eq($host->arrives_at));
        $this->assertTrue($trip->fresh()->next_at->eq($host->arrives_at));
        $this->assertDatabaseMissing('harvest_expedition_members',['expedition_id'=>$id,'departed_at'=>null]);
    }

    public function test_guest_can_join_from_another_garrison_at_the_last_second_and_return_individually(): void
    {
        DB::table('villages')->insert(['id'=>3, 'name'=>'中継村', 'hex_id'=>'middle', 'terrain_code'=>'plain']);
        DB::table('village_neighbors')->delete();
        foreach ([['home','middle'], ['middle','home'], ['middle','away'], ['away','middle']] as [$from, $to]) {
            DB::table('village_neighbors')->insert(['hex_id'=>$from, 'neighbor_hex_id'=>$to]);
        }
        DB::table('characters')->insert([['id'=>2,'user_id'=>2,'village_id'=>3,'specialty'=>1], ['id'=>3,'user_id'=>1,'village_id'=>3,'specialty'=>2]]);
        $url = '/api/villages/away/expeditions';
        DB::table('terrains')->where('code','plain')->update(['harvest_seconds'=>30]);
        $id = $this->postJson($url, $this->booking(mode:'group') + ['minutes'=>1])->assertOk()->json('id');
        DB::table('terrains')->where('code','plain')->update(['harvest_seconds'=>12]);
        $arrival = \Illuminate\Support\Carbon::parse(DB::table('harvest_expeditions')->where('id',$id)->value('harvest_at'));
        $join = "/api/expeditions/$id/members";
        $this->travel(60)->seconds();
        $this->actingAs(User::findOrFail(2));
        $out = $this->getJson($url.'?join='.$id)->assertOk()->json('fairies.0.out');
        $this->travelTo($arrival->copy()->subSeconds($out));
        $this->postJson($join, $this->booking(2))->assertOk();
        $this->assertEquals($arrival->timestamp, strtotime(DB::table('harvest_expedition_members')->where('character_id',2)->value('arrives_at')));
        $this->travel(1)->second();
        $this->actingAs(User::findOrFail(1))->postJson($join,$this->booking(3))->assertConflict();
        $this->getJson($url.'?join='.$id)->assertOk()->assertJsonCount(0,'fairies');
        $this->travelTo($arrival);
        $this->clock();
        $members = \App\Models\HarvestExpedition::findOrFail($id)->members;
        $this->assertDatabaseHas('harvest_expeditions',['id'=>$id,'harvest_seconds'=>12,'state'=>'harvesting']);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertTrue($members[1]->returns_at->lt($members[0]->returns_at));
        $this->travelTo($members[1]->returns_at);
        $this->actingAs(User::findOrFail(2))->getJson('/api/expeditions')->assertOk()->assertJsonPath('unread_count',1);
        $this->assertDatabaseCount('notifications', 1);
        $this->getJson('/api/world/notifications')->assertOk()->assertJsonPath('notices.0.target.kind','result')
            ->assertJsonPath('notices.0.target.id',$id);
        $this->getJson("/api/expeditions/$id/result")->assertOk()->assertJsonPath('id',$id);
        $this->putJson("/api/expeditions/$id/result/read")->assertOk()->assertJsonPath('unread_count',0);
        $this->assertDatabaseHas('characters',['id'=>2,'village_id'=>3,'harvest_expedition_id'=>null]);
        $this->assertDatabaseHas('characters',['id'=>1,'harvest_expedition_id'=>$id]);
        $this->actingAs(User::findOrFail(1))->getJson('/api/expeditions')->assertJsonPath('unread_count',0);
        $this->getJson("/api/expeditions/$id/result")->assertNotFound();
        $this->getJson('/api/world/notifications')->assertOk()->assertJsonCount(0,'notices');
        $this->travelTo($members[0]->returns_at);
        $this->clock();
        $this->clock();
        $this->assertDatabaseCount('notifications', 2);
        $this->getJson('/api/world/notifications')->assertOk()->assertJsonCount(1,'notices');
        $this->getJson("/api/expeditions/$id/result")->assertOk();
        $this->assertDatabaseCount('character_exp_awards',2);
    }

    public function test_village_details_show_the_viewers_personal_and_current_home_mastery_for_the_selected_target(): void
    {
        $away = '/api/villages/away?with_hunting_mastery=1';
        $this->getJson('/api/villages/away')->assertOk()->assertJsonMissingPath('hunting_mastery');
        $this->getJson($away)->assertOk()->assertJsonPath('hunting_mastery', ['personal_bps' => 0, 'village_bps' => 0]);
        DB::table('villages')->insert(['id' => 3, 'name' => '移籍先', 'hex_id' => 'third', 'terrain_code' => 'plain']);
        DB::table('user_hunting_masteries')->insert([
            ['user_id' => 1, 'target_id' => 2, 'mastery_bps' => 10000],
            ['user_id' => 2, 'target_id' => 2, 'mastery_bps' => 100],
            ['user_id' => 1, 'target_id' => 1, 'mastery_bps' => 300],
        ]);
        DB::table('village_hunting_masteries')->insert([
            ['home_id' => 1, 'target_id' => 2, 'mastery_bps' => 20],
            ['home_id' => 3, 'target_id' => 2, 'mastery_bps' => 10000],
            ['home_id' => 1, 'target_id' => 1, 'mastery_bps' => 60],
        ]);
        $this->getJson($away.'&user_id=2&home_id=3')->assertOk()
            ->assertJsonPath('hunting_mastery', ['personal_bps' => 10000, 'village_bps' => 20]);
        $this->getJson('/api/villages/home?with_hunting_mastery=1')->assertOk()->assertJsonPath('hunting_mastery', null);
        $this->actingAs(User::findOrFail(2))->getJson($away)->assertOk()
            ->assertJsonPath('hunting_mastery', ['personal_bps' => 100, 'village_bps' => 20]);
        DB::table('users')->where('id', 1)->update(['village_id' => 3]);
        $this->actingAs(User::findOrFail(1))->getJson($away)->assertOk()
            ->assertJsonPath('hunting_mastery', ['personal_bps' => 10000, 'village_bps' => 10000]);
    }

    public function test_mastery_is_credited_once_to_departure_homes_and_only_actual_growth_counts(): void
    {
        $url = '/api/villages/away/expeditions';
        DB::table('users')->insert(['id'=>3,'name'=>'三人目','village_id'=>2]);
        DB::table('characters')->insert([['id'=>2,'user_id'=>2,'village_id'=>1], ['id'=>3,'user_id'=>3,'village_id'=>1]]);
        // 0.1ポイント未満の空きしかない精霊樹には、残りの0.05ポイントだけ貢献できる。
        DB::table('village_hunting_masteries')->insert(['home_id'=>1,'target_id'=>2,'mastery_bps'=>9995]);
        DB::table('user_hunting_masteries')->insert(['user_id'=>2,'target_id'=>2,'mastery_bps'=>10000]);
        $id = $this->postJson($url,$this->booking(mode:'group') + ['minutes'=>1])->assertOk()->json('id');
        $join = "/api/expeditions/$id/members";
        $this->actingAs(User::findOrFail(2))->postJson($join,$this->booking(2))->assertOk();
        DB::table('users')->where('id',2)->update(['village_id'=>2]);
        $this->travel(20)->seconds();
        $this->getJson('/api/expeditions')->assertJsonPath('trips.0.members.1.awaiting_host',true);
        $this->assertDatabaseCount('village_mastery_contributions',0);
        $this->actingAs(User::findOrFail(3))->postJson($join,$this->booking(3))->assertOk();
        $this->travel(2)->minutes();
        $this->clock();
        $this->clock();
        $this->assertDatabaseHas('village_hunting_masteries',['home_id'=>1,'mastery_bps'=>10000,'harvest_count'=>2]);
        $this->assertDatabaseHas('village_hunting_masteries',['home_id'=>2,'mastery_bps'=>10,'harvest_count'=>1]);
        $this->assertDatabaseHas('village_mastery_contributions',['home_id'=>1,'user_id'=>1,'contribution_bps'=>5]);
        $this->assertDatabaseMissing('village_mastery_contributions',['user_id'=>2]);
        $this->assertDatabaseHas('village_mastery_contributions',['home_id'=>2,'user_id'=>3,'contribution_bps'=>10]);
        foreach ([1=>80,2=>10000,3=>80] as $person=>$bps) {
            $this->assertDatabaseHas('user_hunting_masteries',['user_id'=>$person,'target_id'=>2,'mastery_bps'=>$bps,'harvest_count'=>1]);
        }
        $members = \App\Models\HarvestExpedition::findOrFail($id)->members;
        $this->assertSame([5,0,10],$members->pluck('tree_gain_bps')->all());
        $this->assertSame([80,0,80],$members->pluck('personal_gain_bps')->all());
        $this->assertSame([0,10000,0],$members->pluck('personal_start_bps')->all());
        foreach ($members as $m) {
            $this->assertCount(1,collect($m->rewards)->where('mastery_bonus','personal'));
        }
        $this->actingAs(User::findOrFail(1))->postJson($url,$this->booking())->assertOk();
        $this->travel(2)->minutes();
        $this->clock();
        $next = \App\Models\HarvestExpeditionMember::latest('id')->firstOrFail();
        $this->assertSame(80,$next->personal_start_bps);
        $this->assertSame(10000,$next->tree_start_bps);
        $this->assertCount(1,collect($next->rewards)->where('mastery_bonus','tree'));
    }

    public function test_gps_and_fairies_share_existing_mastery_but_credit_different_amounts(): void
    {
        // 旧ルールで育てた値を維持し、GPSで得た分が次の妖精の出発時点で使われる。
        DB::table('user_hunting_masteries')->insert(['user_id' => 1, 'target_id' => 2, 'mastery_bps' => 100]);
        DB::table('village_hunting_masteries')->insert(['home_id' => 1, 'target_id' => 2, 'mastery_bps' => 20]);
        $gain = DB::transaction(fn () => HuntingMastery::recordGps(1, 1, 2));
        $this->assertSame(['personal_gain_bps' => 120, 'tree_gain_bps' => 30], $gain);
        $this->postJson('/api/villages/away/expeditions', $this->booking())->assertOk();
        $this->travel(2)->minutes();
        $this->clock();
        $this->assertDatabaseHas('harvest_expedition_members', [
            'personal_start_bps' => 220, 'tree_start_bps' => 50, 'personal_gain_bps' => 80, 'tree_gain_bps' => 10,
        ]);
        $this->assertSame(['personal_bps' => 300, 'village_bps' => 60], HuntingMastery::forTarget(1, 1, 2));
        $this->assertDatabaseHas('user_hunting_masteries', [
            'user_id' => 1, 'target_id' => 2, 'harvest_count' => 2, 'gps_harvest_count' => 1,
        ]);
        $this->assertDatabaseHas('village_mastery_contributions', ['home_id' => 1, 'user_id' => 1, 'contribution_bps' => 40]);
    }

    public function test_gps_credit_stops_at_the_shared_cap_and_can_skip_home_credit(): void
    {
        // 上限までの実増分だけを記録し、所属村のない人も個人分は育てられる。
        DB::table('user_hunting_masteries')->insert(['user_id' => 1, 'target_id' => 2, 'mastery_bps' => 9970]);
        DB::table('village_hunting_masteries')->insert(['home_id' => 1, 'target_id' => 2, 'mastery_bps' => 9990]);
        $gain = DB::transaction(fn () => HuntingMastery::recordGps(1, 1, 2));
        $this->assertSame(['personal_gain_bps' => 30, 'tree_gain_bps' => 10], $gain);
        $this->assertSame(['personal_bps' => 10000, 'village_bps' => 10000], HuntingMastery::forTarget(1, 1, 2));
        // 熟練度が上限でもGPSのみの訪問を公開済みのマスと誤認しない。
        $gain = DB::transaction(fn () => HuntingMastery::recordGps(1, 1, 2));
        $this->assertSame(['personal_gain_bps' => 0, 'tree_gain_bps' => 0], $gain);
        $this->assertDatabaseHas('user_hunting_masteries', [
            'user_id' => 1, 'target_id' => 2, 'harvest_count' => 2, 'gps_harvest_count' => 2,
        ]);
        $this->assertDatabaseHas('village_mastery_contributions', ['home_id' => 1, 'user_id' => 1, 'contribution_bps' => 10]);
        $gain = DB::transaction(fn () => HuntingMastery::recordGps(2, null, 2));
        $this->assertSame(['personal_gain_bps' => 120, 'tree_gain_bps' => 0], $gain);
        $this->assertDatabaseMissing('village_mastery_contributions', ['user_id' => 2]);
    }

    public function test_simultaneous_treasure_finds_transfer_the_chest_once(): void
    {
        if (!getenv('EXPEDITION_TEST_SOCKET')) {
            $this->markTestSkipped('使い捨てMariaDBで宝箱のロックを検証する');
        }
        // 別々の所有者から同じマスに同時に到着しても、最初の確定だけが箱を移せる。
        app(\App\Services\TreasureChests::class)->save(null, [
            'name'=>'宝箱A','quantity'=>1,'enabled'=>1,'item_id'=>$this->item('rice'),'cells'=>['home','away'],
        ]);
        DB::table('treasure_chests')->update(['village_id'=>1]);
        DB::disconnect();
        $children = [];
        foreach ([1,2] as $owner) {
            [$read,$write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $pid = pcntl_fork();
            if ($pid === 0) {
                fclose($write);
                fread($read,1);
                try {
                    $result = DB::transaction(function () use ($owner) {
                        $found = app(\App\Services\TreasureChests::class)->findAt(1, $owner, 'fairy');
                        usleep(80000);
                        return $found;
                    }, 3);
                    exit(count($result));
                } catch (\Throwable $error) {
                    fwrite(STDERR, $error->getMessage());
                    exit(2);
                }
            }
            $this->assertGreaterThan(0,$pid);
            fclose($read);
            $children[$pid] = $write;
        }
        foreach ($children as $write) {
            fwrite($write, '1');
            fclose($write);
        }
        $counts = [];
        foreach (array_keys($children) as $pid) {
            pcntl_waitpid($pid,$status);
            $this->assertTrue(pcntl_wifexited($status));
            $counts[] = pcntl_wexitstatus($status);
        }
        sort($counts);
        $this->assertSame([0,1], $counts);
        $this->assertDatabaseCount('treasure_finds',1);
        $this->assertDatabaseHas('treasure_chests',['village_id'=>2,'generation'=>2]);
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
        $this->travel(6)->minutes(); $this->clock();
        $this->assertDatabaseMissing('user_items',['item_id'=>$this->item($code)]);
        // 同じユーザーが3体を参加させても、1体ごとに個人0.8・精霊樹0.1ポイントを加算する。
        $this->assertDatabaseHas('user_hunting_masteries', ['user_id'=>1, 'target_id'=>2, 'mastery_bps'=>240]);
        $this->assertDatabaseHas('village_hunting_masteries', ['home_id'=>1, 'target_id'=>2, 'mastery_bps'=>30]);
        $this->assertDatabaseHas('village_mastery_contributions', ['home_id'=>1, 'user_id'=>1, 'contribution_bps'=>30]);
        $this->assertSame(39, (int)DB::table('user_items')->where('item_id',$this->item('rice'))->sum('quantity'));
        foreach (\App\Models\HarvestExpeditionMember::all() as $member) {
            $this->assertSame(13, (int)collect($member->rewards)->sum('quantity'));
        }
    }

    public function test_overweight_return_keeps_every_item_and_blocks_only_the_next_expedition(): void
    {
        Mail::fake();
        \Illuminate\Support\Facades\Event::fake([\App\Events\WorldNotificationCreated::class, \App\Events\ExperienceUpdated::class]);
        DB::table('users')->where('id', 1)->update(['email' => 'owner@example.test', 'email_verified_at' => now(),
            'notification_preferences' => json_encode(['email_enabled' => true, 'email_return' => true])]);
        DB::table('characters')->where('id', 1)->update(['village_id' => 2]);
        DB::table('character_items')->insert(['character_id' => 1, 'item_id' => $this->item('rice'), 'quantity' => 9]);
        WarehouseStock::change(1, $this->item('midnight_harvest_bells'), 1);
        $this->postJson(self::URL, $this->booking(1, 'midnight_harvest_bells'))->assertOk();
        $this->travel(90)->seconds(); $this->clock();
        $this->assertGreaterThanOrEqual(13, DB::table('character_items')->sum('quantity'));
        $this->postJson(self::URL, $this->booking())->assertConflict();
        $this->getJson(self::URL)->assertJsonCount(0, 'fairies')->assertJsonPath('full_fairies.0.id', 1);
        $notice = Notification::sole();
        $this->assertSame('result', $notice->worldPayload()['target']['kind']);
        $this->assertStringContainsString('所属村に戻して荷下ろし', $notice->formatted_message);
        $this->assertGreaterThan($notice->return_details['capacity'], $notice->return_details['weight']);
        \Illuminate\Support\Facades\Event::assertDispatched(\App\Events\WorldNotificationCreated::class,
            fn ($event) => $event->ownerId === 1 && $event->broadcastWith()['message'] === $notice->formatted_message);
        $this->travel(10)->minutes();
        $this->artisan('world:send-notification-emails')->assertSuccessful();
        Mail::assertSent(WorldNotificationMail::class, fn ($mail) => $mail->body === $notice->formatted_message);
    }

    public function test_switching_off_return_emails_cancels_a_pending_delivery(): void
    {
        Mail::fake();
        DB::table('users')->where('id', 1)->update(['email' => 'owner@example.test', 'email_verified_at' => now()]);
        $this->patchJson('/api/world/settings/notifications', ['email_enabled' => true, 'email_return' => true])->assertOk();
        $this->postJson(self::URL, $this->booking())->assertOk();
        $this->travel(3)->minutes();
        $this->clock();
        $this->assertNotNull(Notification::sole()->mail_due_at);
        $this->patchJson('/api/world/settings/notifications', ['email_return' => false])->assertOk();
        $this->travel(11)->minutes();
        $this->artisan('world:send-notification-emails')->assertSuccessful();
        Mail::assertNothingSent();
        $this->assertNull(Notification::sole()->mail_due_at);
    }

    public function test_reading_an_early_return_does_not_silence_the_same_owners_later_fairy(): void
    {
        Mail::fake();
        DB::table('users')->where('id', 1)->update(['email' => 'owner@example.test', 'email_verified_at' => now(),
            'notification_preferences' => json_encode(['email_enabled' => true, 'email_return' => true])]);
        DB::table('characters')->insert(['id' => 2, 'user_id' => 1, 'village_id' => 1, 'name' => '後続の妖精']);
        $id = $this->postJson('/api/villages/away/expeditions', $this->booking(mode: 'group'))->assertOk()->json('id');
        $this->postJson("/api/expeditions/$id/members", $this->booking(2))->assertOk();
        $trip = HarvestExpedition::findOrFail($id);
        $this->travelTo($trip->harvest_at);
        $this->clock();
        $first = $trip->members()->where('character_id', 1)->sole()->returns_at;
        $second = $first->addMinutes(2);
        $trip->members()->where('character_id', 2)->update(['returns_at' => $second]);
        $this->travelTo($first);
        $this->clock();
        $read = "/api/expeditions/$id/result/read";
        $this->putJson($read, ['character_ids' => [1]])->assertOk()->assertJsonPath('unread_count', 0);
        $this->travelTo($second);
        $this->clock();
        $this->putJson($read, ['character_ids' => [1]])->assertOk()->assertJsonPath('unread_count', 1);
        $this->travel(10)->minutes();
        $this->artisan('world:send-notification-emails')->assertSuccessful();
        Mail::assertSentCount(1);
        Mail::assertSent(WorldNotificationMail::class, fn ($mail) => str_contains($mail->body, '後続の妖精'));
    }

    public static function returnLoads(): array
    {
        return [
            '上限ちょうど' => [2, 0, true],
            '帰着でレベルアップして空きができる' => [2, 1, false],
            '所属村では自動荷下ろし' => [1, 0, false],
        ];
    }

    #[DataProvider('returnLoads')]
    public function test_return_notice_uses_bag_after_experience_and_unloading(int $garrison, int $exp, bool $full): void
    {
        config(['progression.character' => [1 => 0, 2 => 1]]);
        DB::table('characters')->where('id', 1)->update(['village_id' => $garrison]);
        $rice = $this->item('rice');
        DB::table('character_items')->insert(['character_id' => 1, 'item_id' => $rice, 'quantity' => 9]);
        $id = $this->postJson(self::URL, $this->booking())->assertOk()->json('id');
        $trip = HarvestExpedition::findOrFail($id);
        $this->travelTo($trip->harvest_at);
        $this->clock();
        $member = $trip->members()->sole();
        $member->update(['exp' => $exp, 'rewards' => [['item_id' => $rice, 'category' => 'harvest', 'quantity' => 1]]]);
        $this->travelTo($member->returns_at);
        $this->clock();
        $notice = Notification::sole();
        $this->assertSame($member->id, $notice->return_details['member_id']);
        $this->assertSame($full, str_contains($notice->formatted_message, 'バッグがいっぱいです（100 / 100）'));
        $this->assertSame($full, isset($notice->return_details['weight']));
        $this->getJson('/api/expeditions/'.$id.'/result')->assertOk()
            ->assertJsonPath('members.0.unloaded_at_return', $garrison === 1);
        $this->assertNull($notice->mail_due_at);
        $this->assertDatabaseCount('chat_messages', 0);
        $this->assertSame($garrison === 1 ? 0 : 10, (int) DB::table('character_items')->sum('quantity'));
        $this->assertSame($exp ? 2 : 1, (int) DB::table('characters')->value('level'));
    }

    public function test_return_mail_waits_ten_minutes_from_notification_and_honours_both_read_paths_per_fairy(): void
    {
        Mail::fake();
        DB::table('users')->where('id', 1)->update(['email' => 'owner@example.test', 'email_verified_at' => now()]);
        $this->patchJson('/api/world/settings/notifications', ['email_enabled' => true, 'email_return' => true])
            ->assertOk()->assertJsonPath('preferences.email_return', true);
        DB::table('characters')->insert([
            ['id' => 2, 'user_id' => 1, 'village_id' => 1, 'name' => '二人目'],
            ['id' => 3, 'user_id' => 1, 'village_id' => 1, 'name' => '三人目'],
        ]);
        $id = $this->postJson('/api/villages/away/expeditions', $this->booking(mode: 'group'))->assertOk()->json('id');
        foreach ([2, 3] as $fairyId) {
            $this->postJson("/api/expeditions/$id/members", $this->booking($fairyId))->assertOk();
        }
        $this->travel(1)->hour(); // スケジューラーが遅れて帰着をまとめて処理したケース
        $this->clock();
        $notices = Notification::orderBy('id')->get();
        $this->assertCount(3, $notices);
        $this->assertEquals(now()->addMinutes(10)->toDateTimeString(), $notices[2]->mail_due_at);
        $this->getJson('/api/world/notifications')->assertOk()->assertJsonCount(3, 'notices');
        $this->putJson('/api/world/notifications/read', ['ids' => [$notices[0]->id]])->assertOk();
        $this->putJson("/api/expeditions/$id/result/read", ['character_ids' => [2]])->assertOk()->assertJsonPath('unread_count', 1);
        $this->actingAs(User::findOrFail(2))->putJson('/api/world/notifications/read', ['ids' => [$notices[2]->id]])->assertOk();
        $this->travel(599)->seconds();
        $this->artisan('world:send-notification-emails')->assertSuccessful();
        Mail::assertNothingSent();
        $this->travel(1)->second();
        $this->artisan('world:send-notification-emails')->assertSuccessful();
        $this->artisan('world:send-notification-emails')->assertSuccessful();
        Mail::assertSentCount(1);
        Mail::assertSent(WorldNotificationMail::class, fn ($mail) => $mail->hasTo('owner@example.test')
            && $mail->body === $notices[2]->formatted_message && str_contains($mail->body, '三人目'));
        $this->assertSame(0, Notification::whereNotNull('mail_due_at')->count());
        $this->assertDatabaseCount('chat_messages', 0);
    }

    public function test_full_and_overweight_fairies_are_visible_at_their_garrison_but_cannot_depart_or_join(): void
    {
        $rice = $this->item('rice');
        foreach ([2 => 10, 3 => 12, 4 => 12] as $id => $quantity) {
            DB::table('characters')->insert(['id' => $id, 'user_id' => $id === 4 ? 2 : 1, 'village_id' => 1]);
            DB::table('character_items')->insert(['character_id' => $id, 'item_id' => $rice, 'quantity' => $quantity]);
        }

        $this->getJson(self::URL)->assertOk()->assertJsonCount(1, 'fairies')->assertJsonPath('fairies.0.id', 1)
            ->assertJsonCount(2, 'full_fairies')->assertJsonCount(0, 'busy_fairies')
            ->assertJsonPath('full_fairies.0.id', 2)->assertJsonPath('full_fairies.0.origin', 'home')
            ->assertJsonPath('full_fairies.0.steps', 0)->assertJsonPath('full_fairies.0.bag.weight', 100)
            ->assertJsonPath('full_fairies.0.bag.capacity', 100)->assertJsonPath('full_fairies.1.id', 3)
            ->assertJsonPath('full_fairies.1.bag.weight', 120)->assertJsonPath('full_fairies.1.bag.capacity', 100);

        $remote = '/api/villages/away/expeditions';
        $trip = $this->postJson($remote, $this->booking(1, null, 'group'))->assertOk()->json('id');
        $this->getJson($remote.'?join='.$trip)->assertOk()->assertJsonCount(0, 'fairies')
            ->assertJsonCount(2, 'full_fairies')->assertJsonPath('full_fairies.0.steps', 1);
        foreach ([2, 3] as $id) {
            $this->postJson(self::URL, $this->booking($id))->assertConflict();
            $this->postJson("/api/expeditions/$trip/members", $this->booking($id))->assertConflict();
        }
        DB::table('character_items')->where('character_id', 2)->update(['quantity' => 9]);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('fairies.0.id', 2)
            ->assertJsonCount(1, 'full_fairies')->assertJsonPath('full_fairies.0.id', 3);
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
        $this->getJson("/api/expeditions/$id/state")->assertOk()->assertExactJson(['state' => 'cancelled']);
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

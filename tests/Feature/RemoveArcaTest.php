<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\WorldFixture;
use Tests\TestCase;

final class RemoveArcaTest extends TestCase
{
    use WorldFixture;

    public function test_only_the_retired_item_is_removed_from_stock_recipes_and_rewards(): void
    {
        // 通常の構築後に旧品目を別のIDで作り直し、既存環境の移行も確認する。
        $this->assertDatabaseMissing('items', ['code' => 'arca']);
        (require database_path('migrations/2026_12_05_010002_register_arca.php'))->up();
        $arca = DB::table('items')->where('code', 'arca')->sole()->id;
        $ore = DB::table('items')->where('code', 'iron_ore')->sole()->id;
        $recipe = DB::table('craft_recipes')->where('code', 'amber_sword')->sole()->id;
        DB::table('craft_recipe_ingredients')->insert(['recipe_id' => $recipe, 'item_id' => $arca, 'quantity' => 1]);
        foreach (['user_items' => 'user_id', 'character_items' => 'character_id'] as $table => $key) {
            DB::table($table)->insert([
                [$key => 1, 'item_id' => $arca, 'quantity' => 1234567],
                [$key => 1, 'item_id' => $ore, 'quantity' => 7],
            ]);
        }

        // 共通設定・複数候補・単独候補を用意し、受取済みの人には再配布しない。
        (require database_path('migrations/2026_12_07_080000_create_login_bonus_tables.php'))->up();
        DB::table('login_bonus_rewards')->insert([
            ['streak_day' => 0, 'item_id' => $arca, 'quantity' => 1],
            ['streak_day' => 5, 'item_id' => $arca, 'quantity' => 1],
            ['streak_day' => 5, 'item_id' => $ore, 'quantity' => 4],
            ['streak_day' => 6, 'item_id' => $arca, 'quantity' => 1],
        ]);
        (require database_path('migrations/2026_12_15_100000_add_login_bonus_choices.php'))->up();
        DB::table('login_bonus_claims')->insert([
            'user_id' => 1, 'login_date' => '2026-12-17', 'streak_day' => 5, 'granted_at' => '2026-12-17 01:00:00',
            'rewards' => json_encode([['code' => 'arca'], ['code' => 'iron_ore', 'quantity' => 4]], JSON_THROW_ON_ERROR),
        ]);

        $migration = require database_path('migrations/2026_12_17_030000_remove_arca.php');
        $migration->up();
        $migration->up();

        $this->assertDatabaseMissing('items', ['id' => $arca]);
        foreach (['user_items', 'character_items', 'craft_recipe_ingredients', 'login_bonus_rewards'] as $table) {
            $this->assertDatabaseMissing($table, ['item_id' => $arca]);
        }
        foreach (['user_items', 'character_items'] as $table) {
            $this->assertDatabaseHas($table, ['item_id' => $ore, 'quantity' => 7]);
        }
        $this->assertDatabaseHas('craft_recipe_ingredients', ['recipe_id' => $recipe, 'item_id' => $ore, 'quantity' => 3]);
        $this->assertDatabaseHas('login_bonus_days', ['streak_day' => 5, 'select_count' => 1]);
        $this->assertDatabaseHas('login_bonus_rewards', ['streak_day' => 5, 'item_id' => $ore, 'quantity' => 4]);
        $this->assertDatabaseMissing('login_bonus_days', ['streak_day' => 6]);
        $bell = DB::table('items')->where('code', 'twin_harvest_bell')->sole()->id;
        $this->assertDatabaseHas('login_bonus_rewards', ['streak_day' => 0, 'item_id' => $bell, 'quantity' => 1]);
        $claim = DB::table('login_bonus_claims')->where('user_id', 1)->sole();
        $this->assertSame('2026-12-17 01:00:00', $claim->granted_at);
        $this->assertSame([['code' => 'iron_ore', 'quantity' => 4]], json_decode($claim->rewards, true));
    }

    public function test_empty_drop_slots_stop_without_resetting_gps_or_pending_expeditions(): void
    {
        // 廃止品だけの枠と他の候補が残る枠を、現地収穫・妖精それぞれに用意する。
        (require database_path('migrations/2026_12_05_010002_register_arca.php'))->up();
        $arca = DB::table('items')->where('code', 'arca')->sole()->id;
        $ore = DB::table('items')->where('code', 'iron_ore')->sole()->id;
        $prefixes = ['village_gps_drop', 'village_special_drop'];
        foreach ($prefixes as $prefix) {
            DB::table($prefix.'_tables')->insert(['village_id' => 1, 'normal_rate_bps' => 300, 'rare_rate_bps' => 100]);
            foreach ([['normal', $arca], ['rare', $arca], ['rare', $ore]] as [$rarity, $id]) {
                DB::table($prefix.'_items')->insert([
                    'village_id' => 1, 'item_id' => $id, 'rarity' => $rarity,
                    'initial_quantity' => 2, 'remaining_quantity' => 1, 'weight' => 1,
                ]);
            }
        }

        // 直近のGPS収穫と帰着待ちの遠征には、残すべき品目も含める。
        $kept = ['code' => 'iron_ore', 'item_id' => $ore, 'quantity' => 2];
        $lines = [['code' => 'arca', 'item_id' => $arca, 'quantity' => 1], $kept];
        DB::table('gps_harvest_states')->insert([
            'user_id' => 1, 'request_id' => (string) Str::uuid(), 'harvested_at' => '2026-12-17 01:00:00',
            'result' => json_encode(['village_id' => 1, 'rewards' => $lines], JSON_THROW_ON_ERROR),
        ]);
        $trip = DB::table('harvest_expeditions')->insertGetId([
            'origin_id' => 1, 'target_id' => 2, 'mode' => 'solo', 'state' => 'returning', 'route' => '[]',
        ]);
        DB::table('harvest_expedition_members')->insert([
            'expedition_id' => $trip, 'character_id' => 1, 'user_id' => 1, 'reference' => (string) Str::uuid(),
            'fingerprint' => str_repeat('a', 64), 'host' => true, 'level' => 1, 'specialty' => 1,
            'equipment' => '[]', 'supplies' => '[]', 'exp' => 10, 'rewards' => json_encode($lines, JSON_THROW_ON_ERROR),
        ]);

        (require database_path('migrations/2026_12_17_030000_remove_arca.php'))->up();

        foreach ($prefixes as $prefix) {
            $this->assertDatabaseHas($prefix.'_tables', ['village_id' => 1, 'normal_rate_bps' => 0, 'rare_rate_bps' => 100]);
            $this->assertDatabaseMissing($prefix.'_items', ['item_id' => $arca]);
            $this->assertDatabaseHas($prefix.'_items', ['item_id' => $ore, 'remaining_quantity' => 1]);
        }
        $gps = DB::table('gps_harvest_states')->where('user_id', 1)->sole();
        $this->assertStringStartsWith('2026-12-17 01:00:00', $gps->harvested_at);
        $this->assertEquals(['village_id' => 1, 'rewards' => [$kept]], json_decode($gps->result, true));
        $member = DB::table('harvest_expedition_members')->where('expedition_id', $trip)->sole();
        $this->assertNull($member->settled_at);
        $this->assertSame(10, (int) $member->exp);
        $this->assertEquals([$kept], json_decode($member->rewards, true));
    }
}

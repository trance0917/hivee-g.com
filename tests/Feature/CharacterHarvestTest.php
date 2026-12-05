<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CharacterHarvestTest extends TestCase
{
    private const URL = '/api/characters/1/harvest';

    protected function setUp(): void
    {
        parent::setUp();
        // 独立したSQLite上で、抽選・在庫・限定品・受取記録を実際のDB取引で検証する。
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->unsignedBigInteger('village_id'); $t->softDeletes();
        });
        Schema::create('terrains', function (Blueprint $t) {
            $t->string('code')->primary(); $t->string('name');
        });
        Schema::create('villages', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('terrain_code');
        });
        Schema::create('characters', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('village_id');
            $t->unsignedInteger('level')->default(1); $t->unsignedInteger('specialty')->default(1);
            $t->unsignedBigInteger('destination_village_id')->nullable(); $t->json('travel_path')->nullable();
            $t->timestamp('departed_at')->nullable(); $t->timestamp('arrives_at')->nullable(); $t->timestamps();
            $t->dateTime('stationed_at')->nullable();
        });
        Schema::create('terrain_harvest_items', function (Blueprint $t) {
            $t->id(); $t->string('terrain_code'); $t->integer('specialty')->nullable();
            $t->string('rarity'); $t->unsignedBigInteger('item_id');
        });
        foreach (['2026_11_30_010000', '2026_11_30_010001', '2026_11_30_010003', '2026_11_30_010004',
            '2026_11_30_010006', '2026_12_01_010000', '2026_12_02_010000', '2026_12_02_010001'] as $prefix) {
            (require glob(database_path("migrations/{$prefix}_*.php"))[0])->up();
        }
        DB::table('item_categories')->insert([['id' => 1, 'code' => 'harvest', 'name' => '収穫物'],
            ['id' => 2, 'code' => 'consumable', 'name' => '消費品'],
            ['id' => 3, 'code' => 'other', 'name' => 'その他']]);
        foreach (glob(database_path('migrations/2026_12_05_01000*_*.php')) as $file) {
            (require $file)->up();
        }
        DB::table('terrains')->insert(['code' => 'plain', 'name' => '平地']);
        DB::table('villages')->insert([['id' => 1, 'name' => '所属村', 'terrain_code' => 'plain'],
            ['id' => 2, 'name' => '旅先', 'terrain_code' => 'plain']]);
        DB::table('users')->insert([['id' => 1, 'name' => '所有者', 'village_id' => 1],
            ['id' => 2, 'name' => '別の人', 'village_id' => 1]]);
        DB::table('characters')->insert(['id' => 1, 'user_id' => 1, 'village_id' => 1]);
        $item = DB::table('items')->insertGetId(['code' => 'rice', 'category_id' => 1, 'name' => '米', 'unit_weight' => 10]);
        foreach ([1, 2, null] as $group) {
            foreach ($group ? ['normal', 'rare', 'super_rare'] : ['epic'] as $rarity) {
                DB::table('terrain_harvest_items')->insert(['terrain_code' => 'plain', 'specialty' => $group,
                    'rarity' => $rarity, 'item_id' => $item]);
            }
        }
        $this->actingAs(User::findOrFail(1));
    }

    private function item(string $code): int
    {
        return (int) DB::table('items')->where('code', $code)->value('id');
    }

    private function requestData(?string $bell, int $sequence = 1, int $village = 1): array
    {
        return ['bell_code' => $bell, 'sequence' => $sequence, 'village_id' => $village];
    }

    public static function bells(): array
    {
        return [[null, 1], ['twin_harvest_bell', 2], ['golden_harvest_bells', 3], ['midnight_harvest_bells', 4]];
    }

    #[DataProvider('bells')]
    public function test_harvest_consumes_once_and_replays_the_same_reward(?string $bell, int $count): void
    {
        $this->getJson(self::URL)->assertOk()->assertJsonCount(3, 'bells')->assertJsonPath('bells.0.quantity', 0);
        if ($bell) {
            DB::table('user_items')->insert(['user_id' => 1, 'item_id' => $this->item($bell), 'quantity' => 1]);
        }
        $input = $this->requestData($bell);
        $this->postJson(self::URL, $input)->assertOk()->assertJsonPath('rewards.0.quantity', $count)
            ->assertJsonPath('state.next_sequence', 2)->assertJsonPath('state.weight', 10 * $count);
        $this->postJson(self::URL, $input)->assertOk()->assertJsonPath('rewards.0.quantity', $count);
        $this->assertDatabaseCount('character_harvests', 1);
        $this->assertDatabaseCount('user_items', 0);
        $this->assertDatabaseHas('character_items', ['item_id' => $this->item('rice'), 'quantity' => $count]);
    }

    public function test_remote_warehouse_movement_ownership_and_stock_are_enforced(): void
    {
        $code = 'golden_harvest_bells';
        DB::table('user_items')->insert(['user_id' => 1, 'item_id' => $this->item($code), 'quantity' => 1]);
        DB::table('characters')->where('id', 1)->update(['village_id' => 2]);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('bells.1.quantity', 0);
        $this->postJson(self::URL, $this->requestData($code, 1, 2))->assertConflict();
        $this->postJson(self::URL, $this->requestData(null))->assertConflict();
        DB::table('characters')->where('id', 1)->update(['destination_village_id' => 1]);
        $this->postJson(self::URL, $this->requestData(null, 1, 2))->assertConflict();
        $this->actingAs(User::findOrFail(2));
        $this->getJson(self::URL)->assertNotFound();
        $this->postJson(self::URL, $this->requestData($code, 1, 2))->assertNotFound();
        $this->assertDatabaseCount('character_harvests', 0);
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'quantity' => 1]);
    }

    public function test_full_bag_stops_next_harvest_and_limited_stock_is_drawn_only_once(): void
    {
        $code = 'midnight_harvest_bells';
        $rice = $this->item('rice');
        DB::table('character_items')->insert([['character_id' => 1, 'item_id' => $this->item($code), 'quantity' => 1],
            ['character_id' => 1, 'item_id' => $rice, 'quantity' => 9]]);
        DB::table('village_special_drop_tables')->insert(['village_id' => 1, 'normal_rate_bps' => 10000, 'rare_rate_bps' => 0]);
        DB::table('village_special_drop_items')->insert(['village_id' => 1, 'rarity' => 'normal', 'item_id' => $rice,
            'initial_quantity' => 3, 'remaining_quantity' => 3, 'weight' => 1]);
        $this->postJson(self::URL, $this->requestData($code))->assertOk()->assertJsonPath('rewards.0.quantity', 5)
            ->assertJsonPath('state.weight', 140)->assertJsonPath('rewards.0.village_bonus', true);
        $this->postJson(self::URL, $this->requestData(null, 2))->assertConflict();
        $this->postJson(self::URL, $this->requestData(null, 1))->assertConflict();
        $this->assertDatabaseHas('village_special_drop_items', ['remaining_quantity' => 2]);
    }
}

<?php
namespace Tests\Concerns;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 収穫と討伐は同じ倉庫・経路・妖精を使用する。両機能を同一のテスト用スキーマで検証。
trait WorldFixture
{
    protected function setUp(): void
    {
        parent::setUp();
        // 並列テストだけはネットワークから隔離した使い捨てDBのソケットを指定する。
        if ($socket = getenv('EXPEDITION_TEST_SOCKET')) {
            $this->assertMatchesRegularExpression('~^/tmp/hivee-shop-mysql\.[A-Za-z0-9]+/mysql\.sock$~D', $socket);
            config(['database.default'=>'mysql', 'database.connections.mysql.unix_socket'=>$socket,
                'database.connections.mysql.database'=>'harvest_test', 'database.connections.mysql.username'=>'root',
                'database.connections.mysql.password'=>'', 'database.connections.mysql.url'=>null]);
        }
        // 独立したテストDB上で、抽選・在庫・限定品・受取記録を実際のDB取引で検証する。
        Schema::create('users', function (Blueprint $t) {
            // 初回の村選択前や所属解除後も、本番と同じく未所属でログインできる。
            $t->id(); $t->string('name'); $t->unsignedBigInteger('village_id')->nullable(); $t->softDeletes();
            $t->string('email')->nullable(); $t->timestamp('email_verified_at')->nullable(); $t->timestamps();
        });
        (require database_path('migrations/2026_10_13_233548_create_notifications_table.php'))->up();
        Schema::create('chat_messages', function (Blueprint $t) {
            $t->id(); $t->softDeletes();
        });
        (require database_path('migrations/2026_12_07_040000_add_world_notification_settings.php'))->up();
        (require database_path('migrations/2026_12_07_050000_add_return_details_to_notifications.php'))->up();
        Schema::create('terrains', function (Blueprint $t) {
            $t->integer('sort_order')->default(0); $t->timestamps();
            $t->boolean('can_pass')->default(true); $t->decimal('movement_cost')->default(1);
            $t->string('code')->primary(); $t->string('name'); $t->boolean('is_developable')->default(true);
            // 中心候補と周囲候補は独立した地形設定。
            $t->boolean('is_territory_eligible')->default(true);
        });
        Schema::create('villages', function (Blueprint $t) {
            $t->string('hex_id'); $t->boolean('can_pass')->nullable();
            $t->id(); $t->string('name'); $t->string('terrain_code'); $t->boolean('is_developable')->nullable();
            $t->boolean('is_territory_eligible')->nullable();
            $t->unsignedBigInteger('center_village_id')->nullable();
            $t->unsignedBigInteger('mayor_user_id')->nullable();
            $t->timestamp('founded_at')->nullable();
            // 遠征中の廃村も扱えるようにする。通常のテスト村には期限を設けない。
            $t->dateTime('disbands_at')->nullable();
        });
        Schema::create('characters', function (Blueprint $t) {
            $t->id(); $t->string('name')->default('こはく'); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('village_id');
            // 本人専用の妖精詳細でも任意の顔画像を参照する。
            $t->string('avatar')->nullable();
            $t->unsignedInteger('exp')->default(0); $t->unsignedInteger('level')->default(1); $t->unsignedInteger('specialty')->default(1);
            $t->unsignedBigInteger('destination_village_id')->nullable(); $t->json('travel_path')->nullable();
            $t->timestamp('departed_at')->nullable(); $t->timestamp('arrives_at')->nullable(); $t->timestamps();
            $t->dateTime('stationed_at')->nullable();
        });
        Schema::create('terrain_harvest_items', function (Blueprint $t) {
            $t->id(); $t->string('terrain_code'); $t->integer('specialty')->nullable();
            $t->string('rarity'); $t->unsignedBigInteger('item_id');
        });
        foreach (['2026_11_30_010000', '2026_11_30_010001', '2026_11_30_010003', '2026_11_30_010004',
            '2026_11_30_010005', '2026_11_30_010006', '2026_11_30_010007', '2026_11_30_010008',
            '2026_11_30_010009', '2026_11_30_010010', '2026_12_01_010000', '2026_12_02_010000', '2026_12_02_010001',
            '2026_12_05_050000'] as $prefix) {
            (require glob(database_path("migrations/{$prefix}_*.php"))[0])->up();
        }
        DB::table('item_categories')->insert([['id' => 1, 'code' => 'harvest', 'name' => '収穫物'],
            ['id' => 2, 'code' => 'consumable', 'name' => '消費品'],
            ['id' => 3, 'code' => 'other', 'name' => 'その他'], ['id' => 4, 'code' => 'equipment', 'name' => '装備品']]);
        foreach (glob(database_path('migrations/2026_12_05_01000*_*.php')) as $file) {
            (require $file)->up();
        }
        foreach (['reed', 'hare_fur', 'iron_ore', 'mugwort'] as $code) {
            DB::table('items')->insert(['code' => $code, 'category_id' => 1, 'name' => $code]);
        }
        (require database_path('migrations/2026_12_05_050001_register_starter_weapons.php'))->up();
        DB::table('terrains')->insert(['code' => 'plain', 'name' => '平地']);
        DB::table('villages')->insert([['id' => 1, 'name' => '所属村', 'hex_id' => 'home', 'terrain_code' => 'plain'],
            ['id' => 2, 'name' => '旅先', 'hex_id' => 'away', 'terrain_code' => 'plain']]);
        // 既存の2村は開村済みで、未編入の狩場は必要なテストで個別に作る。
        DB::table('villages')->update(['center_village_id' => DB::raw('id')]);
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
        foreach (glob(database_path('migrations/2026_12_05_06000*_*.php')) as $file) {
            (require $file)->up();
        }
        (require database_path('migrations/2026_12_06_210000_create_harvest_expeditions.php'))->up();
        (require database_path('migrations/2026_12_08_010000_create_user_harvest_collection.php'))->up();
        (require database_path('migrations/2026_12_08_010000_register_village_collectibles.php'))->up();
        (require database_path('migrations/2026_12_07_000000_add_expedition_rendezvous_and_mastery.php'))->up();
        (require database_path('migrations/2026_12_06_220000_add_result_read_at_to_expedition_members.php'))->up();
        (require database_path('migrations/2026_12_10_010000_record_harvest_unload_at_return.php'))->up();
        (require database_path('migrations/2026_12_06_230000_add_shop_price_coins_to_items.php'))->up();
        (require database_path('migrations/2026_12_06_231000_add_harvest_duration.php'))->up();
        (require database_path('migrations/2026_12_06_232000_initialize_terrain_harvest_seconds.php'))->up();
        (require database_path('migrations/2026_12_06_234000_promote_expedition_consumables.php'))->up();
        (require database_path('migrations/2026_12_06_235000_initialize_shop_item_prices.php'))->up();
        (require database_path('migrations/2026_12_07_070000_add_inventory_discards.php'))->up();
        (require database_path('migrations/2026_12_16_100000_create_world_bosses.php'))->up();
        (require database_path('migrations/2026_12_21_010100_prepare_disbanded_stations.php'))->up();
        // 現地収穫と妖精の遠征が共通の熟練度・別々の限定在庫を使える状態を再現する。
        (require database_path('migrations/2026_12_16_110000_create_village_gps_drops.php'))->up();
        (require database_path('migrations/2026_12_16_110050_add_gps_count_to_masteries.php'))->up();
        (require database_path('migrations/2026_12_16_110100_create_gps_harvest_states.php'))->up();
        // 現地収穫は全域の待機時間に加えてマスごとの期限を同じ行に記録する。
        (require database_path('migrations/2026_12_27_140000_add_cell_cooldowns_to_gps_harvest_states.php'))->up();
        // 初期武器の旧レシピを作成した後に、本体と同じ順序で廃止品を除去する。
        (require database_path('migrations/2026_12_17_030000_remove_arca.php'))->up();
        // 妖精・GPSで同じ箱の現在地を使う。
        (require database_path('migrations/2026_12_20_040000_create_treasure_chests.php'))->up();
        DB::table('terrains')->where('code', 'plain')->update(['harvest_seconds' => 0]);
        Schema::create('village_neighbors', function (Blueprint $t) {
            $t->string('hex_id'); $t->string('neighbor_hex_id');
        });
        DB::table('village_neighbors')->insert([['hex_id'=>'home','neighbor_hex_id'=>'away'], ['hex_id'=>'away','neighbor_hex_id'=>'home']]);
        \Illuminate\Support\Facades\Event::fake([\App\Events\ExperienceUpdated::class]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-06 09:00:00', 'UTC'));
        $this->actingAs(User::findOrFail(1));
    }

    /** 既存の経路を1辺のままにし、H3の直線距離だけ4マスにして両者の取り違えを検出する。 */
    private function fourCellsAway(): string
    {
        // 最小の遠征用スキーマにも、行動範囲を決める精霊樹のLvを用意する。
        if (!Schema::hasColumn('villages', 'level')) {
            Schema::table('villages', fn (Blueprint $t) => $t->unsignedInteger('level')->default(1));
        }
        // h3-js の gridPathCells で中継地点も取得できる実在の解像度8マスを使用。
        $home = '882e600aa1fffff';
        $away = '882e600ac5fffff';
        DB::table('villages')->where('id', 1)->update(['hex_id' => $home]);
        DB::table('villages')->where('id', 2)->update(['hex_id' => $away]);
        foreach (['hex_id', 'neighbor_hex_id'] as $column) {
            DB::table('village_neighbors')->where($column, 'home')->update([$column => $home]);
            DB::table('village_neighbors')->where($column, 'away')->update([$column => $away]);
        }
        return $away;
    }
}

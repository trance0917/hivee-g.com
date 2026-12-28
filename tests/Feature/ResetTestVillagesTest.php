<?php

namespace Tests\Feature;

use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ResetTestVillagesTest extends TestCase
{
    private const APPLY = ['--apply' => true, '--database' => ':memory:'];

    protected function setUp(): void
    {
        parent::setUp();
        // 開発用の接続設定を引き継がず、テストごとに独立したメモリDBだけを利用する。
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::connection()->getPdo()->exec(<<<'SQL'
            CREATE TABLE villages (
                id INTEGER PRIMARY KEY, hex_id TEXT, center_village_id INTEGER REFERENCES villages(id),
                founded_at TEXT, disbands_at TEXT, mayor_user_id INTEGER, has_had_residents INTEGER, name TEXT,
                name_changed_at TEXT, flag_filename TEXT, level INTEGER, exp INTEGER,
                terrain_code TEXT, is_developable INTEGER, is_territory_eligible INTEGER
            );
            INSERT INTO villages VALUES (8, 'a', 8, NULL, NULL, 1, 1, '若葉村', '2026-12-10', 'flag.png', 6, 4000, 'plain', 1, 0);
            INSERT INTO villages VALUES (9, 'b', NULL, NULL, NULL, NULL, 0, NULL, NULL, NULL, 1, 0, 'river', 0, 1);
            CREATE TABLE village_neighbors (hex_id TEXT, neighbor_hex_id TEXT);
            INSERT INTO village_neighbors VALUES ('a', 'b');
            CREATE TABLE users (
                id INTEGER PRIMARY KEY, village_id INTEGER REFERENCES villages(id), village_joined_at TEXT,
                village_transfer_available_at TEXT, village_transfer_token TEXT, village_naming_pending INTEGER,
                village_journey TEXT
            );
            INSERT INTO users VALUES (1, 8, '2026-12-10', '2026-12-11', 'test', 1, NULL);
            CREATE TABLE characters (
                id INTEGER PRIMARY KEY, user_id INTEGER, village_id INTEGER NOT NULL REFERENCES villages(id),
                level INTEGER, stationed_at TEXT, destination_village_id INTEGER, arrives_at TEXT,
                harvest_expedition_id INTEGER, boss_sortie_id INTEGER
            );
            INSERT INTO characters VALUES (10, 1, 8, 23, '2026-12-10', NULL, NULL, NULL, NULL);
            CREATE TABLE harvest_expeditions (state TEXT);
            INSERT INTO harvest_expeditions VALUES ('done'), ('cancelled');
            CREATE TABLE boss_sorties (settled_at INTEGER);
            INSERT INTO boss_sorties VALUES (2000);
            CREATE TABLE character_items (character_id INTEGER, quantity INTEGER);
            INSERT INTO character_items VALUES (10, 15);
            CREATE TABLE user_hunting_masteries (user_id INTEGER, target_id INTEGER, mastery_bps INTEGER);
            INSERT INTO user_hunting_masteries VALUES (1, 8, 80);
            CREATE TABLE village_special_drop_items (village_id INTEGER, remaining_quantity INTEGER);
            INSERT INTO village_special_drop_items VALUES (8, 3);
            CREATE TABLE spirit_tree_events (village_id INTEGER);
            CREATE TABLE spirit_tree_progress (village_id INTEGER);
            CREATE TABLE village_hunting_masteries (home_id INTEGER);
            CREATE TABLE village_mastery_contributions (home_id INTEGER);
            INSERT INTO spirit_tree_events VALUES (8);
            INSERT INTO spirit_tree_progress VALUES (8);
            INSERT INTO village_hunting_masteries VALUES (8);
            INSERT INTO village_mastery_contributions VALUES (8);
            CREATE TABLE chat_messages (type INTEGER, target_id INTEGER, deleted_at TEXT);
            INSERT INTO chat_messages VALUES (1, NULL, NULL), (2, 8, NULL), (3, NULL, NULL), (4, NULL, NULL), (9, 8, NULL);
            CREATE TABLE notifications (notification_type INTEGER, related_id INTEGER, mail_due_at TEXT);
            INSERT INTO notifications VALUES (400, 8, 'later'), (600, 8, 'later'), (300, 8, 'later');
            SQL);
        // 旧村の募集文もテスト用初期化で消す。新しい開村時に公開しない。
        (require database_path('migrations/2026_12_26_080000_add_recruitment_message_to_villages.php'))->up();
        // テスト用の初期化も村民向け方針を消去する。
        (require database_path('migrations/2026_12_27_070000_add_policy_message_to_villages.php'))->up();
        DB::table('villages')->where('id', 8)->update(['policy_message' => '村内の連絡', 'policy_updated_at' => now()]);
        DB::table('villages')->where('id', 8)->update(['recruitment_message' => '若葉村へ', 'recruitment_updated_at' => now()]);
    }

    public function test_preview_and_incorrect_confirmation_never_change_data(): void
    {
        $this->artisan('villages:reset-test')->assertSuccessful();
        $this->artisan('villages:reset-test', ['--apply' => true])->assertFailed();
        $this->artisan('villages:reset-test', ['--apply' => true, '--database' => 'another'])->assertFailed();
        $this->app->instance('env', 'production');
        $this->artisan('villages:reset-test', self::APPLY)->assertFailed();
        $this->assertNotReset();
    }

    public function test_new_villages_and_unfinished_trips_stop_the_whole_operation(): void
    {
        // 開村した日付・周辺の確保のどちらかだけでも新制度の土地とみなす。
        DB::table('villages')->where('id', 8)->update(['founded_at' => now()]);
        $this->artisan('villages:reset-test', self::APPLY)->assertFailed();
        DB::table('villages')->where('id', 8)->update(['founded_at' => null]);
        DB::table('villages')->where('id', 9)->update(['center_village_id' => 8]);
        $this->artisan('villages:reset-test', self::APPLY)->assertFailed();
        DB::table('villages')->where('id', 9)->update(['center_village_id' => null]);
        foreach (['destination_village_id', 'harvest_expedition_id', 'boss_sortie_id'] as $column) {
            DB::table('characters')->update([$column => 9]);
            $this->artisan('villages:reset-test', self::APPLY)->assertFailed();
            DB::table('characters')->update([$column => null]);
        }
        DB::table('harvest_expeditions')->insert(['state' => 'waiting']);
        $this->artisan('villages:reset-test', self::APPLY)->assertFailed();
        DB::table('harvest_expeditions')->where('state', 'waiting')->delete();
        DB::table('boss_sorties')->insert(['settled_at' => null]);
        $this->artisan('villages:reset-test', self::APPLY)->assertFailed();
        $this->assertNotReset();
    }

    public function test_local_application_must_be_in_maintenance_mode_before_applying(): void
    {
        // 本物の保守ファイルを作成せず、保守開始の前後で本適用の可否が切り替わることを確認する。
        $this->app->instance('env', 'local');
        $this->mock(MaintenanceMode::class)->shouldReceive('active')->twice()->andReturn(false, true);
        $this->artisan('villages:reset-test', self::APPLY)->assertFailed();
        $this->assertNotReset();
        $this->artisan('villages:reset-test', self::APPLY)->assertSuccessful();
    }

    public function test_only_legacy_membership_and_village_progress_are_reset_once(): void
    {
        $this->artisan('villages:reset-test', self::APPLY)->assertSuccessful();
        $this->assertDatabaseHas('users', ['id' => 1, 'village_id' => null, 'village_naming_pending' => 0,
            'village_joined_at' => null, 'village_transfer_available_at' => null, 'village_transfer_token' => null]);
        $this->assertDatabaseHas('villages', ['id' => 8, 'hex_id' => 'a', 'center_village_id' => null,
            'mayor_user_id' => null, 'has_had_residents' => 0, 'name' => null, 'flag_filename' => null,
            'recruitment_message' => null, 'recruitment_updated_at' => null,
            'policy_message' => null, 'policy_updated_at' => null,
            'name_changed_at' => null, 'level' => 1, 'exp' => 0, 'terrain_code' => 'plain',
            'is_developable' => 1, 'is_territory_eligible' => 0]);
        $this->assertDatabaseHas('villages', ['id' => 9, 'terrain_code' => 'river', 'is_territory_eligible' => 1]);
        $this->assertDatabaseHas('village_neighbors', ['hex_id' => 'a', 'neighbor_hex_id' => 'b']);
        $this->assertDatabaseHas('characters', ['id' => 10, 'village_id' => 8, 'level' => 23, 'stationed_at' => null]);
        $this->assertDatabaseHas('character_items', ['character_id' => 10, 'quantity' => 15]);
        $this->assertDatabaseHas('user_hunting_masteries', ['user_id' => 1, 'mastery_bps' => 80]);
        $this->assertDatabaseHas('village_special_drop_items', ['village_id' => 8, 'remaining_quantity' => 3]);
        $this->assertDatabaseCount('harvest_expeditions', 2);
        $this->assertDatabaseCount('boss_sorties', 1);
        foreach (['spirit_tree_events', 'spirit_tree_progress', 'village_hunting_masteries', 'village_mastery_contributions'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        // 旧村の限定チャットと交流広場だけを非表示にし、ほかの発言は保持する。
        $this->assertDatabaseCount('chat_messages', 5);
        $this->assertSame([2, 9], DB::table('chat_messages')->whereNotNull('deleted_at')->orderBy('type')->pluck('type')->all());
        $this->assertDatabaseCount('notifications', 3);
        $this->assertSame([300], DB::table('notifications')->whereNotNull('mail_due_at')->pluck('notification_type')->all());
        $this->artisan('villages:reset-test', self::APPLY)->assertFailed();
    }

    public function test_failure_on_last_write_rolls_back_earlier_changes(): void
    {
        // 最後の村更新が失敗しても先に処理した履歴・所属を失わない。
        DB::unprepared("CREATE TRIGGER fail_reset BEFORE UPDATE ON villages BEGIN SELECT RAISE(ABORT, 'failure'); END");
        $this->artisan('villages:reset-test', self::APPLY)->assertFailed();
        $this->assertNotReset();
    }

    private function assertNotReset(): void
    {
        $this->assertDatabaseHas('villages', ['id' => 8, 'center_village_id' => 8, 'level' => 6]);
        $this->assertDatabaseHas('users', ['id' => 1, 'village_id' => 8]);
        $this->assertDatabaseHas('characters', ['id' => 10, 'stationed_at' => '2026-12-10']);
        $this->assertDatabaseCount('spirit_tree_events', 1);
        $this->assertDatabaseHas('chat_messages', ['type' => 2, 'deleted_at' => null]);
    }
}

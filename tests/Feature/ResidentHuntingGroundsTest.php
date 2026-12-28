<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class ResidentHuntingGroundsTest extends TestCase
{
    private const PROFILE = '/api/world/users/2';
    private const MAP = self::PROFILE.'/hunting-grounds';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        // 村民手帳と狩場地図を同一の実績で比較する。所属村や現在の妖精がなくても履歴は残る。
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('text_id')->nullable();
            $table->string('avatar')->nullable();
            $table->foreignId('village_id')->nullable();
            $table->softDeletes();
        });
        Schema::create('villages', function (Blueprint $table) {
            $table->id();
            $table->string('hex_id')->unique();
        });
        Schema::create('characters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('name');
            $table->integer('slot');
            $table->integer('level');
            $table->integer('specialty');
        });
        Schema::create('harvest_expeditions', function (Blueprint $table) {
            $table->id();
            $table->string('state');
        });
        Schema::create('harvest_expedition_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->foreignId('expedition_id');
            $table->boolean('cancelled');
            $table->json('rewards')->nullable();
        });
        (require database_path('migrations/2026_12_07_000000_add_expedition_rendezvous_and_mastery.php'))->up();
        (require database_path('migrations/2026_12_16_110050_add_gps_count_to_masteries.php'))->up();
        (require database_path('migrations/2026_12_07_010000_create_user_follows.php'))->up();
        DB::table('users')->insert([['id' => 1, 'name' => '閲覧者'], ['id' => 2, 'name' => '対象の村民']]);
    }

    public function test_public_bio_is_returned_for_the_opened_resident_only(): void
    {
        // 他人の手帳も改行を保持する。フォロー一覧の共通カードには本文を流さない。
        (require database_path('migrations/2026_12_19_020000_add_bio_to_users.php'))->up();
        $bio = "海辺で活動中\n🌱";
        DB::table('users')->where('id', 2)->update(['bio' => $bio]);
        $this->actingAs(User::findOrFail(1))->getJson(self::PROFILE)->assertOk()->assertJsonPath('bio', $bio);
        $this->getJson('/api/world/users/1')->assertOk()->assertJsonPath('bio', null);
        $this->assertArrayNotHasKey('bio', User::findOrFail(2)->toArray());
    }

    public function test_map_requires_a_profile_and_returns_an_empty_list_for_a_new_resident(): void
    {
        $this->getJson(self::MAP)->assertUnauthorized();
        $this->actingAs(User::findOrFail(1));
        $this->getJson(self::MAP)->assertOk()->assertExactJson(['grounds' => []]);
        $this->getJson('/api/world/users/999/hunting-grounds')->assertNotFound();
        DB::table('users')->where('id', 1)->update(['name' => '']);
        $this->actingAs(User::findOrFail(1))->getJson(self::MAP)->assertConflict();
    }

    public function test_only_the_owner_sees_gps_only_locations_in_map_and_counts(): void
    {
        // 実地だけで訪れた場所は本人限定。妖精も訪れた場所は共有した熟練度で表示する。
        DB::table('villages')->insert([
            ['id' => 1, 'hex_id' => '882e6105edfffff'],
            ['id' => 2, 'hex_id' => '882e61053bfffff'],
        ]);
        DB::table('user_hunting_masteries')->insert([
            ['user_id' => 2, 'target_id' => 1, 'harvest_count' => 1, 'gps_harvest_count' => 1, 'mastery_bps' => 120],
            ['user_id' => 2, 'target_id' => 2, 'harvest_count' => 100, 'gps_harvest_count' => 50, 'mastery_bps' => 10000],
        ]);
        $this->actingAs(User::findOrFail(1));
        $this->getJson(self::MAP.'?viewer=2')->assertOk()->assertExactJson(['grounds' => [
            ['hex_id' => '882e61053bfffff', 'mastered' => true],
        ]]);
        $this->getJson(self::PROFILE)->assertOk()->assertJsonPath('visited', 1)->assertJsonPath('mastery', 100);
        // 他人には両方で訪れた場所についても、GPSを使ったかどうかを開示しない。
        $this->getJson(self::MAP.'?source=gps&viewer=2')->assertForbidden();
        $this->getJson(self::MAP.'?source=fairy')->assertOk()->assertJsonCount(1, 'grounds');
        $this->actingAs(User::findOrFail(2));
        $this->getJson(self::MAP)->assertOk()->assertJsonCount(2, 'grounds');
        $this->getJson(self::PROFILE)->assertOk()->assertJsonPath('visited', 2)->assertJsonPath('mastery', 101.2);
        // 妖精だけの訪問を追加し、本人のタブがそれぞれの実績を返すことを確かめる。
        DB::table('villages')->insert(['id' => 3, 'hex_id' => '882e610533fffff']);
        DB::table('user_hunting_masteries')->insert([
            'user_id' => 2, 'target_id' => 3, 'harvest_count' => 1, 'gps_harvest_count' => 0, 'mastery_bps' => 80,
        ]);
        $this->getJson(self::MAP.'?source=gps')->assertOk()->assertExactJson(['grounds' => [
            ['hex_id' => '882e6105edfffff', 'mastered' => false],
            ['hex_id' => '882e61053bfffff', 'mastered' => true],
        ]])->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson(self::MAP.'?source=fairy')->assertOk()->assertExactJson(['grounds' => [
            ['hex_id' => '882e61053bfffff', 'mastered' => true],
            ['hex_id' => '882e610533fffff', 'mastered' => false],
        ]]);
        $this->getJson(self::MAP.'?source=unknown')->assertUnprocessable();
    }

    public function test_map_matches_the_displayed_residents_totals_without_revealing_mastery_values(): void
    {
        DB::table('villages')->insert([
            ['id' => 1, 'hex_id' => '882e6105edfffff'],
            ['id' => 2, 'hex_id' => '882e61053bfffff'],
            ['id' => 3, 'hex_id' => '882e610533fffff'],
        ]);
        DB::table('user_hunting_masteries')->insert([
            ['user_id' => 2, 'target_id' => 1, 'harvest_count' => 99, 'mastery_bps' => 9999],
            ['user_id' => 2, 'target_id' => 2, 'harvest_count' => 120, 'mastery_bps' => 10000],
            ['user_id' => 2, 'target_id' => 3, 'harvest_count' => 0, 'mastery_bps' => 10000],
            ['user_id' => 1, 'target_id' => 3, 'harvest_count' => 1, 'mastery_bps' => 100],
        ]);

        // 同じマスで何度収穫しても1件。閲覧者やクエリで指定した別人の実績は混ぜない。
        $this->actingAs(User::findOrFail(1));
        $this->getJson(self::PROFILE)->assertOk()->assertJsonPath('visited', 2)
            ->assertJsonPath('mastered', 1)->assertJsonPath('mastery', 199.99)->assertJsonMissingPath('grounds');
        $this->getJson(self::MAP.'?user_id=1')->assertOk()->assertExactJson(['grounds' => [
            ['hex_id' => '882e6105edfffff', 'mastered' => false],
            ['hex_id' => '882e61053bfffff', 'mastered' => true],
        ]]);
        $this->getJson('/api/world/users/1/hunting-grounds')->assertOk()->assertExactJson(['grounds' => [
            ['hex_id' => '882e610533fffff', 'mastered' => false],
        ]]);
    }
}

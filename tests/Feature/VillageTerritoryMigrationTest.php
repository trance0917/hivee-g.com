<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class VillageTerritoryMigrationTest extends TestCase
{
    public function test_migration_preserves_occupied_centers_without_claiming_undeveloped_land(): void
    {
        // 旧マップには開村歴のないH3セルと、すでに育てた村の両方が入っている。
        Schema::create('terrains', function (Blueprint $t) {
            $t->string('code')->primary();
            $t->string('name');
            $t->boolean('is_developable')->default(false);
        });
        Schema::create('villages', function (Blueprint $t) {
            $t->id();
            $t->string('terrain_code')->default('plain');
            $t->string('name')->nullable();
            $t->string('flag_filename')->nullable();
            $t->boolean('has_had_residents')->default(false);
            $t->integer('level')->default(1);
            $t->integer('exp')->default(0);
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('village_id');
            $t->timestamp('village_joined_at')->nullable();
            $t->softDeletes();
        });
        Schema::create('characters', function (Blueprint $t) {
            $t->unsignedBigInteger('village_id');
            $t->unsignedBigInteger('destination_village_id')->nullable();
        });
        Schema::create('village_mastery_contributions', function (Blueprint $t) {
            $t->unsignedBigInteger('home_id');
            $t->unsignedBigInteger('user_id');
            $t->integer('contribution_bps');
        });
        foreach (['plain', 'mountain', 'river', 'shallow_sea', 'bridge', 'sea', 'shrine', 'temple', 'amusement'] as $code) {
            DB::table('terrains')->insert(['code' => $code, 'name' => $code, 'is_developable' => $code === 'plain']);
        }
        DB::table('villages')->insert([['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4]]);
        DB::table('villages')->insert(['id' => 5, 'name' => '旧村', 'level' => 2, 'exp' => 500]);
        DB::table('characters')->insert(['village_id' => 3, 'destination_village_id' => 4]);
        foreach ([1 => 50, 2 => 150, 3 => 300] as $user => $points) {
            DB::table('users')->insert(['id' => $user, 'village_id' => 2, 'deleted_at' => $user === 3 ? now() : null]);
            DB::table('village_mastery_contributions')->insert(['home_id' => 2, 'user_id' => $user, 'contribution_bps' => $points]);
        }

        $migration = require database_path('migrations/2026_12_19_030000_add_village_territories.php');
        $migration->up();
        $this->assertSame([null, 2, 3, 4, 5], DB::table('villages')->orderBy('id')->pluck('center_village_id')->all());
        $this->assertDatabaseHas('villages', ['id' => 2, 'mayor_user_id' => 2]);
        $this->assertDatabaseHas('villages', ['id' => 5, 'mayor_user_id' => null, 'name' => '旧村', 'exp' => 500]);
        $this->assertEqualsCanonicalizing(['shrine', 'temple', 'amusement'],
            DB::table('terrains')->where('is_territory_eligible', false)->pluck('code')->all());
        $this->assertDatabaseHas('terrains', ['code' => 'river', 'is_developable' => false, 'is_territory_eligible' => true]);
        // 既存データでは入村歴のない土地と有人村を除いて、導入時点から7日後を期限にする。
        $at = $this->freezeSecond();
        $vacancies = require database_path('migrations/2026_12_21_010000_schedule_village_disbandment.php');
        $vacancies->up();
        $this->assertSame([3, 4, 5], DB::table('villages')->where('disbands_at', $at->copy()->addDays(7))->orderBy('id')->pluck('id')->all());
        $this->assertSame(2, DB::table('villages')->whereNull('disbands_at')->count());
        $vacancies->down();
        $migration->down();
        $this->assertDatabaseCount('villages', 5);
        $this->assertDatabaseHas('villages', ['name' => '旧村', 'level' => 2, 'exp' => 500]);
        $this->assertFalse(Schema::hasColumn('villages', 'center_village_id'));
    }
}

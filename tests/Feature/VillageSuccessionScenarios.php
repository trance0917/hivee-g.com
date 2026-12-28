<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Village;
use App\Models\Notification;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** 村長の交代は、村と本人の所属がまとめて確定した場合だけ反映される。 */
trait VillageSuccessionScenarios
{
    public function test_seven_empty_days_release_only_the_old_village_and_allow_a_clean_refounding(): void
    {
        // 入村テストの地図に、廃村処理が参照する記録を追加する。
        $this->prepareLand();
        // 移籍と村長交代の確認には通行できる経路が必要。
        $this->connectTransferVillages(self::RING_A[0], '882e60eaa3fffff');
        (require database_path('migrations/2026_12_05_070000_add_village_transfer_state_to_users.php'))->up();
        foreach (['spirit_tree_events', 'spirit_tree_progress'] as $table) {
            Schema::create($table, fn (Blueprint $t) => $t->unsignedBigInteger('village_id'));
        }
        foreach (['harvest_expedition_members', 'boss_sorties'] as $table) {
            Schema::create($table, fn (Blueprint $t) => $t->unsignedBigInteger('home_id')->nullable());
        }
        (require database_path('migrations/2026_12_21_010100_prepare_disbanded_stations.php'))->up();
        Schema::create('chat_messages', function (Blueprint $t) {
            $t->integer('type');
            $t->unsignedBigInteger('target_id');
        });
        $disk = Storage::fake('public');
        $at = $this->freezeSecond();
        $founder = User::create(['name' => '初代']);
        $url = '/api/villages/'.self::CENTER_A;
        $version = $this->actingAs($founder)->getJson($url.'/selection')->assertOk()->json('version');
        $this->postJson($url.'/found', compact('version'))->assertOk();
        $home = $founder->fresh()->village;
        $id = $home->id;
        $home->update(['name' => '朝日村', 'name_changed_at' => $at, 'flag_filename' => 'old.png', 'exp' => 500, 'level' => 2]);
        // 同じ場所の再開村に、以前の村長の呼びかけが残らないことも確認する。
        $home->update(['recruitment_message' => '朝日村へようこそ', 'recruitment_updated_at' => $at]);
        // 廃村した村の内向きの方針も次の村には渡さない。
        $home->update(['policy_message' => '奉納は自由', 'policy_updated_at' => $at]);
        $disk->put("villages/{$id}/old.png", 'old');
        $away = '/api/villages/882e60eaa3fffff/transfer';
        $quote = $this->getJson($away)->assertOk()->json();
        $this->postJson($away, $quote + ['reference' => (string) Str::uuid()])->assertOk();
        $deadline = $at->copy()->addDays(7);
        $this->assertTrue($home->fresh()->disbands_at->equalTo($deadline));
        foreach (['spirit_tree_events', 'spirit_tree_progress'] as $table) {
            DB::table($table)->insert([['village_id' => $id], ['village_id' => 9]]);
        }
        foreach (['harvest_expedition_members', 'boss_sorties'] as $table) {
            DB::table($table)->insert(['home_id' => $id]);
        }
        DB::table('village_hunting_masteries')->insert([['home_id' => $id, 'target_id' => 9], ['home_id' => 9, 'target_id' => $id]]);
        DB::table('user_hunting_masteries')->insert(['user_id' => $founder->id, 'target_id' => $id]);
        DB::table('village_mastery_contributions')->insert(['home_id' => $id, 'user_id' => $founder->id]);
        // 廃村対象の広場だけを消し、他村の広場と個人の発言を残す。
        DB::table('chat_messages')->insert([
            ['type' => 2, 'target_id' => $id], ['type' => 2, 'target_id' => 9], ['type' => 4, 'target_id' => $id],
            ['type' => 9, 'target_id' => $id], ['type' => 9, 'target_id' => 9],
        ]);
        foreach ([Notification::TYPE_VILLAGE_LEVEL, Notification::TYPE_VILLAGE_NAME, Notification::TYPE_FOLLOW] as $type) {
            DB::table('notifications')->insert(['notification_type' => $type, 'user_id' => $founder->id, 'related_id' => $id]);
        }
        // 駐屯中・帰還待ち・移動中は人口に含めず、他のプレイヤーのデータを保護する。
        $fairy = ['user_id' => $founder->id, 'village_id' => $id, 'name' => '妖精', 'specialty' => 1];
        $staying = DB::table('characters')->insertGetId($fairy + ['slot' => 1]);
        DB::table('equipment_instances')->insert(['user_id' => $founder->id, 'carrier_id' => $staying]);
        DB::table('characters')->insert($fairy + ['slot' => 2, 'harvest_expedition_id' => 11]);
        DB::table('characters')->insert($fairy + ['slot' => 3, 'boss_sortie_id' => 12]);
        DB::table('characters')->insert(['slot' => 4, 'village_id' => 9, 'destination_village_id' => $id] + $fairy);
        $this->travelTo($deadline->copy()->subSecond());
        $this->artisan('villages:disband-due')->expectsOutput('廃村 0 件')->assertSuccessful();
        $this->assertSame(7, Village::where('center_village_id', $id)->count());
        $disk->assertExists("villages/{$id}/old.png");
        $this->travelTo($deadline);
        $newcomer = User::create(['name' => '次の開村者']);
        $this->actingAs($newcomer)->postJson($url.'/join')->assertUnprocessable();
        // 中心を解放する直前で障害を起こす。村旗・履歴・妖精の配置をすべて維持し、次の回でやり直せる。
        $failOnce = true;
        Village::updating(function (Village $village) use ($id, &$failOnce) {
            if ($failOnce && $village->id === $id && $village->center_village_id === null) {
                $failOnce = false;
                throw new \RuntimeException('廃村直前の障害テスト');
            }
        });
        $this->artisan('villages:disband-due')->assertFailed();
        $this->assertSame(7, Village::where('center_village_id', $id)->count());
        $this->assertDatabaseHas('characters', ['slot' => 1, 'village_id' => $id]);
        $this->assertDatabaseHas('equipment_instances', ['carrier_id' => $staying]);
        $this->assertDatabaseCount('chat_messages', 5);
        $disk->assertExists("villages/{$id}/old.png");
        $this->artisan('villages:disband-due')->expectsOutput('廃村 1 件')->assertSuccessful();
        $this->artisan('villages:disband-due')->expectsOutput('廃村 0 件')->assertSuccessful();
        $disk->assertMissing("villages/{$id}/old.png");
        $this->assertDatabaseMissing('villages', ['center_village_id' => $id]);
        $this->assertDatabaseHas('villages', ['id' => $id, 'name' => null, 'name_changed_at' => null, 'level' => 1,
            'recruitment_message' => null, 'recruitment_updated_at' => null,
            'policy_message' => null, 'policy_updated_at' => null,
            'exp' => 0, 'disbands_at' => null, 'mayor_user_id' => null, 'founded_at' => null, 'flag_filename' => null]);
        foreach (['spirit_tree_events', 'spirit_tree_progress'] as $table) {
            $this->assertDatabaseCount($table, 1);
            $this->assertDatabaseHas($table, ['village_id' => 9]);
        }
        foreach (['harvest_expedition_members', 'boss_sorties'] as $table) {
            $this->assertDatabaseHas($table, ['home_id' => null]);
        }
        $this->assertDatabaseHas('characters', ['slot' => 1, 'village_id' => 9]);
        $this->assertDatabaseHas('equipment_instances', ['carrier_id' => null]);
        $this->assertDatabaseHas('characters', ['slot' => 2, 'station_lost' => true, 'harvest_expedition_id' => 11]);
        $this->assertDatabaseHas('characters', ['slot' => 3, 'station_lost' => true, 'boss_sortie_id' => 12]);
        $this->assertDatabaseHas('characters', ['slot' => 4, 'village_id' => 9, 'destination_village_id' => null]);
        $this->assertDatabaseCount('village_mastery_contributions', 0);
        $this->assertDatabaseCount('village_hunting_masteries', 1);
        $this->assertDatabaseHas('village_hunting_masteries', ['home_id' => 9, 'target_id' => $id]);
        $this->assertDatabaseCount('user_hunting_masteries', 1);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseHas('notifications', ['notification_type' => Notification::TYPE_FOLLOW]);
        $this->assertDatabaseCount('chat_messages', 3);
        $this->assertDatabaseMissing('chat_messages', ['type' => 9, 'target_id' => $id]);
        $this->assertDatabaseHas('chat_messages', ['type' => 9, 'target_id' => 9]);
        $this->assertDatabaseMissing('chat_messages', ['type' => 2, 'target_id' => $id]);
        $version = $this->getJson($url.'/selection')->assertOk()->assertJsonPath('kind', 'found')->json('version');
        $this->postJson($url.'/found', compact('version'))->assertOk()->assertJsonPath('user.village_naming_pending', true);
        $this->assertSame($newcomer->id, $home->fresh()->mayor_user_id);
        // 期限情報が誤って残っても、在籍者のいる村では消去しない。
        $home->fresh()->update(['disbands_at' => now()->subMinute()]);
        $this->artisan('villages:disband-due')->expectsOutput('廃村 0 件')->assertSuccessful();
        $this->assertNull($home->fresh()->disbands_at);
        $this->assertSame(7, Village::where('center_village_id', $id)->count());
    }

    public function test_only_the_mayor_can_nominate_an_active_resident_and_otherwise_mastery_decides(): void
    {
        $this->connectTransferVillages();
        (require database_path('migrations/2026_12_05_070000_add_village_transfer_state_to_users.php'))->up();
        $home = '/api/villages/882e60eaa1fffff';
        $away = '/api/villages/882e60eaa3fffff';
        $successors = '/api/villages/mayor/successors';
        $this->getJson($successors)->assertUnauthorized();
        $this->freezeSecond();
        foreach (['初代', '指名', '先住', '最多', '同点'] as $name) {
            $users[] = $actor = User::create(['name' => $name]);
            $this->actingAs($actor)->postJson($home.'/join')->assertOk();
            $this->travel(1)->second();
        }
        [$first, $named, $senior, $top, $tied] = $users;
        $outsider = User::create(['name' => '他村']);
        $this->actingAs($outsider)->postJson($away.'/join')->assertOk();
        // 旧村での功績・退村した人・自分の功績を除き、同点なら先に入った人が先頭になる。
        DB::table('village_mastery_contributions')->insert([
            ['user_id' => $top->id, 'home_id' => 8, 'contribution_bps' => 1234],
            ['user_id' => $tied->id, 'home_id' => 8, 'contribution_bps' => 1234],
            ['user_id' => $outsider->id, 'home_id' => 8, 'contribution_bps' => 3000],
            ['user_id' => $first->id, 'home_id' => 8, 'contribution_bps' => 5000],
            ['user_id' => $senior->id, 'home_id' => 9, 'contribution_bps' => 9999],
        ]);
        $this->actingAs($first)->getJson($successors)->assertOk()->assertJsonPath('is_mayor', true)
            ->assertJsonCount(4, 'candidates')->assertJsonPath('candidates.0.name', '最多')
            ->assertJsonPath('candidates.0.contribution', 12.34)->assertJsonPath('candidates.0.id', $top->id);
        $transfer = function (User $user) use ($away): array {
            return $this->actingAs($user)->getJson($away.'/transfer')->assertOk()->json() + ['reference' => (string) Str::uuid()];
        };
        $input = $transfer($senior);
        $this->getJson($successors)->assertJsonPath('is_mayor', false)->assertJsonCount(0, 'candidates');
        $this->postJson($away.'/transfer', $input + ['successor_id' => $named->id])->assertUnprocessable();
        $input = $transfer($first);
        foreach ([$outsider, $first] as $invalid) {
            $this->postJson($away.'/transfer', $input + ['successor_id' => $invalid->id])
                ->assertUnprocessable()->assertJsonValidationErrors('successor_id');
            $this->assertSame(8, $first->fresh()->village_id);
            $this->assertSame($first->id, Village::findOrFail(8)->mayor_user_id);
        }
        $input['successor_id'] = $named->id;
        $named->forceFill(['text_id' => 'changed'])->save();
        $this->postJson($away.'/transfer', $input)->assertOk();
        $this->postJson($away.'/transfer', $input)->assertOk();
        $this->getJson($home)->assertJsonPath('mayor_name', '指名');
        $this->postJson($away.'/transfer', $transfer($named))->assertOk();
        $this->getJson($home)->assertJsonPath('mayor_name', '最多');
        $this->assertSame($outsider->id, Village::findOrFail(9)->mayor_user_id);
    }

    public function test_withdrawal_hands_over_the_village_and_the_next_resident_keeps_its_tree_and_land(): void
    {
        (require database_path('migrations/2026_10_13_231000_create_user_social_accounts_table.php'))->up();
        (require database_path('migrations/2026_09_02_145325_create_personal_access_tokens_table.php'))->up();
        $this->prepareLand();
        $home = '/api/villages/'.self::CENTER_A;
        $founder = User::create(['name' => '初代']);
        $next = User::create(['name' => '二代']);
        $version = $this->actingAs($founder)->getJson($home.'/selection')->json('version');
        $this->postJson($home.'/found', compact('version'))->assertOk();
        $village = $founder->fresh()->village;
        $village->update(['name' => '水辺村', 'level' => 2, 'exp' => 500]);
        $this->actingAs($next)->postJson($home.'/join')->assertOk();
        $this->actingAs($founder->fresh(), 'web')->get('/account/withdraw')->assertOk()->assertSee('二代');
        $withdraw = ['account' => $founder->id, 'confirm' => 1];
        $this->post('/account/withdraw', $withdraw + ['successor_id' => 999])->assertSessionHasErrors('successor_id');
        $this->assertSame($founder->id, $village->fresh()->mayor_user_id);
        $this->post('/account/withdraw', $withdraw + ['successor_id' => $next->id])->assertRedirect('/');
        $this->assertSame($next->id, $village->fresh()->mayor_user_id);
        $this->assertNull($village->fresh()->disbands_at);
        $at = $this->freezeSecond();
        $this->actingAs($next->fresh(), 'web')->post('/account/withdraw', ['account' => $next->id, 'confirm' => 1])->assertRedirect('/');
        $this->assertNull($village->fresh()->mayor_user_id);
        // 期限の1秒前なら再入村でき、廃村予定が解除される。
        $deadline = $at->copy()->addDays(7);
        $this->assertTrue($village->fresh()->disbands_at->equalTo($deadline));
        $this->travelTo($deadline->copy()->subSecond());
        auth()->forgetGuards();
        $newcomer = User::create(['name' => '三代']);
        $this->actingAs($newcomer)->getJson($home.'/selection')->assertOk()->assertJsonPath('kind', 'join')
            ->assertJsonPath('disbands_at', $deadline->toISOString())
            ->assertJsonPath('name', '水辺村')->assertJsonPath('level', 2)->assertJsonCount(7, 'cells');
        $this->postJson($home.'/join')->assertOk()->assertJsonPath('user.village_naming_pending', false);
        $this->assertSame($newcomer->id, $village->fresh()->mayor_user_id);
        $this->assertNull($village->fresh()->disbands_at);
        $this->travel(2)->seconds();
        $this->artisan('villages:disband-due')->expectsOutput('廃村 0 件')->assertSuccessful();
        $this->assertSame('水辺村', $village->fresh()->name);
        // もう一度無人になれば、前回の残り時間を持ち越さず丸7日を数え直す。
        $newDeadline = now()->addDays(7);
        $this->actingAs($newcomer->fresh(), 'web')->post('/account/withdraw', ['account' => $newcomer->id, 'confirm' => 1])->assertRedirect('/');
        $this->assertTrue($village->fresh()->disbands_at->equalTo($newDeadline));
    }

    public function test_reselecting_home_places_existing_fairies_on_the_center_only_after_joining(): void
    {
        // テスト村の初期化後は、再選択まで旧セルに駐屯者を表示しない。
        $owner = User::create(['name' => '再選択']);
        $fairy = DB::table('characters')->insertGetId(['user_id' => $owner->id, 'slot' => 1, 'village_id' => 8,
            'name' => 'みどり', 'specialty' => 2]);
        $this->actingAs($owner)->getJson('/api/villages/882e60eaa1fffff')->assertJsonPath('stationed_characters_count', 0);
        $this->postJson('/api/villages/882e60eaa3fffff/travel/'.$fairy, ['origin_id' => 8, 'seconds' => 10])
            ->assertConflict()->assertJsonPath('message', '先に所属村を選んでください。');
        $this->postJson('/api/villages/882e60eaa3fffff/join')->assertOk();
        $this->assertDatabaseHas('characters', ['id' => $fairy, 'village_id' => 9, 'name' => 'みどり']);
        $this->getJson('/api/villages/882e60eaa3fffff')->assertJsonPath('stationed_characters_count', 1);
    }
}

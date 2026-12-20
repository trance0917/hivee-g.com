<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Village;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** 村長の交代は、村と本人の所属がまとめて確定した場合だけ反映される。 */
trait VillageSuccessionScenarios
{
    public function test_only_the_mayor_can_nominate_an_active_resident_and_otherwise_mastery_decides(): void
    {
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
        $this->actingAs($next->fresh(), 'web')->post('/account/withdraw', ['account' => $next->id, 'confirm' => 1])->assertRedirect('/');
        $this->assertNull($village->fresh()->mayor_user_id);
        auth()->forgetGuards();
        $newcomer = User::create(['name' => '三代']);
        $this->actingAs($newcomer)->getJson($home.'/selection')->assertOk()->assertJsonPath('kind', 'join')
            ->assertJsonPath('name', '水辺村')->assertJsonPath('level', 2)->assertJsonCount(7, 'cells');
        $this->postJson($home.'/join')->assertOk()->assertJsonPath('user.village_naming_pending', false);
        $this->assertSame($newcomer->id, $village->fresh()->mayor_user_id);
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

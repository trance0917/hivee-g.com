<?php

namespace Tests\Feature;

use App\Events\ExperienceUpdated;
use App\Models\Character;
use App\Models\User;
use App\Models\Village;
use App\Services\ExperienceService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialUser;
use Tests\TestCase;

class CreateCharacterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // このAPIが使用する適用後スキーマを、一時SQLite上に用意する。
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('text_id')->nullable()->unique();
            $table->string('email')->default('');
            $table->string('password')->default('');
            $table->string('api_token')->nullable()->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->rememberToken();
            $table->unsignedBigInteger('village_id')->nullable();
            $table->string('avatar')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        (require database_path('migrations/2026_11_26_000000_add_village_joined_at_to_users_table.php'))->up();
        // 村名のフォールバックと初期滞在村を、異なる2つのセルで検証する。
        Schema::create('terrains', function (Blueprint $table) {
            $table->string('code')->primary();
            $table->string('name');
            $table->boolean('is_developable')->nullable();
            $table->boolean('can_pass')->default(true);
            $table->string('color')->default('#aaccee');
        });
        Schema::create('prefectures', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->integer('order_sort')->default(0);
            $table->softDeletes();
        });
        Schema::create('village_neighbors', function (Blueprint $table) {
            $table->id();
            $table->string('hex_id');
            $table->string('neighbor_hex_id');
            $table->unique(['hex_id', 'neighbor_hex_id']);
        });
        Schema::create('villages', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('level')->default(1);
            $table->unsignedBigInteger('exp')->default(0);
            $table->string('hex_id')->unique();
            $table->string('name')->nullable();
            $table->string('terrain_code');
            $table->unsignedInteger('prefecture_id')->nullable();
            $table->boolean('is_developable')->nullable();
            $table->boolean('can_pass')->nullable();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->timestamps();
        });
        DB::table('terrains')->insert(['code' => 'plain', 'name' => '平地', 'is_developable' => true]);
        DB::table('villages')->insert([
            ['id' => 8, 'hex_id' => '882e60eaa1fffff', 'name' => '若葉村', 'terrain_code' => 'plain', 'latitude' => 34.71, 'longitude' => 135.51],
            ['id' => 9, 'hex_id' => '882e60eaa3fffff', 'name' => null, 'terrain_code' => 'plain', 'latitude' => 34.72, 'longitude' => 135.52],
        ]);
        Schema::create('characters', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('level')->default(1);
            $table->unsignedBigInteger('exp')->default(0);
            $table->foreignId('user_id')->constrained();
            $table->unsignedTinyInteger('slot');
            $table->string('name');
            $table->unsignedTinyInteger('specialty');
            $table->foreignId('village_id')->constrained('villages');
            $table->string('avatar')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'slot']);
        });
    }

    public function test_first_social_login_requires_profile_setup_and_can_resume_before_joining(): void
    {
        (require database_path('migrations/2026_10_13_231000_create_user_social_accounts_table.php'))->up();
        (require database_path('migrations/2026_10_13_233548_create_notifications_table.php'))->up();
        Mail::fake();
        $provider = \Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->andReturn((new SocialUser)->map([
            'id' => 'new-social-account',
            'name' => 'SNS側の名前',
            'email' => null,
            'avatar' => null,
        ]));
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $this->get('/login/google/callback')->assertRedirect('/profile/setup');
        $user = User::firstOrFail();
        $this->assertSame('', $user->name);
        $this->assertNull($user->text_id);
        $this->get('/logout')->assertRedirect('/');
        $this->get('/login/google/callback')->assertRedirect('/profile/setup');
        $this->assertDatabaseCount('users', 1);

        $this->getJson('/api/initial-data')->assertJsonPath('user.profile_setup_required', true);
        $this->postJson('/api/villages/882e60eaa1fffff/join')->assertConflict();
        $this->postJson('/api/characters', ['name' => '妖精', 'specialty' => 1])->assertConflict();
        $this->postJson('/api/chat/send', ['message' => '** こんにちは'])->assertConflict();
        $this->postJson('/api/profile/setup', ['name' => '花子', 'text_id' => 'HaNa-Ko_1'])
            ->assertOk()->assertJsonPath('user.name', '花子')->assertJsonPath('user.text_id', 'hana-ko_1')
            ->assertJsonPath('user.profile_setup_required', false);
        $this->postJson('/api/profile/setup', ['name' => '別名', 'text_id' => 'another_id'])
            ->assertOk()->assertJsonPath('user.text_id', 'hana-ko_1')->assertJsonPath('user.name', '花子');

        // 同じアプリで連続リクエストを実行するテストでは、APIが選んだ認証ガードを戻す。
        auth()->shouldUse('web');
        $this->get('/logout')->assertRedirect('/');
        auth()->forgetGuards();
        $this->get('/login/google/callback')->assertRedirect('/world');
        $this->postJson('/api/villages/882e60eaa1fffff/join')->assertOk();
    }

    public function test_existing_accounts_keep_their_profile_and_public_ids_are_case_insensitive(): void
    {
        (require database_path('migrations/2026_10_13_231000_create_user_social_accounts_table.php'))->up();
        $existing = User::create(['name' => '既存ユーザー', 'email' => 'existing@example.test']);
        $existing->forceFill(['text_id' => 'Existing_ID'])->save();
        $provider = \Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->andReturn((new SocialUser)->map([
            'id' => 'new-link',
            'name' => '置き換えないSNS名',
            'email' => $existing->email,
            'avatar' => null,
        ]));
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $this->get('/login/google/callback')->assertRedirect('/world');
        $this->assertAuthenticatedAs($existing);
        $this->getJson('/api/initial-data')->assertJsonPath('user.name', '既存ユーザー')
            ->assertJsonPath('user.text_id', 'Existing_ID')->assertJsonPath('user.profile_setup_required', false);
        $this->assertDatabaseCount('users', 1);

        $pending = (new User(['name' => '']))->forceFill(['text_id' => null]);
        $pending->save();
        $this->actingAs($pending);
        $this->getJson('/api/profile/setup/text-id?text_id=EXISTING_id')->assertJsonPath('available', false);
        $this->getJson('/api/profile/setup/text-id?text_id=New-ID_1')->assertJsonPath('available', true);
        $this->postJson('/api/profile/setup', ['name' => '同じ名前も使用可', 'text_id' => 'existing_ID'])
            ->assertUnprocessable()->assertJsonValidationErrors('text_id');
        $this->postJson('/api/profile/setup', ['name' => '１２３', 'text_id' => '新しいID'])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'text_id']);
        $this->assertTrue($pending->fresh()->requiresProfileSetup());
    }

    public function test_creation_returns_initial_data_and_retry_keeps_one_character(): void
    {
        $user = User::create(['name' => 'test']);
        $this->actingAs($user);
        // 最初の妖精には入村が必要。確定後は選んだ村からスタートする。
        $this->postJson('/api/characters', ['name' => 'あ', 'specialty' => 1])->assertConflict();
        $this->postJson('/api/villages/882e60eaa1fffff/join')->assertOk()->assertJsonPath('user.village_id', 8);
        $response = $this->postJson('/api/characters', ['name' => str_repeat('あ', 16), 'specialty' => 1, 'user_id' => 999, 'village_id' => 999]);
        $response->assertOk()->assertJsonCount(1, 'characters')->assertJsonPath('characters.0.user_id', $user->id)
            ->assertJsonPath('characters.0.village_id', 8)
            ->assertJsonPath('characters.0.stay_village.hex_id', '882e60eaa1fffff');
        $this->assertSame($this->getJson('/api/initial-data')->json(), $response->json());
        $this->postJson('/api/characters', ['name' => '変更', 'specialty' => 2])->assertOk();
        $this->assertDatabaseCount('characters', 1);
        $this->assertDatabaseHas('characters', ['name' => str_repeat('あ', 16), 'specialty' => 1]);
        $this->actingAs(User::create(['name' => 'other']));
        $this->postJson('/api/villages/882e60eaa3fffff/join')->assertOk();
        $this->postJson('/api/characters', ['name' => str_repeat('あ', 16), 'specialty' => 2])->assertOk();
        $this->assertDatabaseCount('characters', 2);

        // 所属村と妖精の滞在村が異なっても、所有妖精だけの滞在座標を返す。
        DB::table('characters')->where('user_id', $user->id)->update(['village_id' => 9]);
        $this->actingAs($user)->getJson('/api/initial-data')->assertOk()
            ->assertJsonCount(1, 'characters')
            ->assertJsonPath('user.village.hex_id', '882e60eaa1fffff')
            ->assertJsonPath('characters.0.stay_village.hex_id', '882e60eaa3fffff')
            ->assertJsonPath('characters.0.stay_village.latitude', 34.72)
            ->assertJsonPath('characters.0.stay_village.longitude', 135.52);

        $this->getJson('/api/villages/882e60eaa1fffff')->assertOk()
            ->assertJsonPath('id', 8)->assertJsonPath('name', '若葉村')
            ->assertJsonPath('residents_count', 1)->assertJsonPath('stationed_characters_count', 0);
        $this->getJson('/api/villages/882e60eaa3fffff')->assertOk()
            ->assertJsonPath('id', 9)->assertJsonPath('name', '平地')->assertJsonPath('level', 1)
            ->assertJsonPath('residents_count', 1)->assertJsonPath('stationed_characters_count', 2);
    }

    public function test_first_village_selection_uses_terrain_name_and_cannot_transfer_membership(): void
    {
        // 表示・キャンセル相当のGETは所属を変更しない。確定済みの再送だけを許す。
        $village = '/api/villages/882e60eaa1fffff';
        $other = '/api/villages/882e60eaa3fffff';
        $this->postJson($village.'/join')->assertUnauthorized();
        $user = User::create(['name' => 'test']);
        $this->actingAs($user);
        $this->getJson($village)->assertOk()->assertJsonPath('name', '若葉村');
        $this->getJson($other)->assertOk()->assertJsonPath('name', '平地');
        $this->postJson('/api/villages/882e60eaa5fffff/join')->assertNotFound();
        $this->assertNull($user->fresh()->village_id);
        // 未所属のときは梅田を使い、入村後の初期データからは選んだ村の座標を取得できる。
        $this->getJson('/api/initial-data')->assertOk()->assertJsonPath('user.village', null);
        $this->assertNull($user->fresh()->village_joined_at);
        $joinedAt = $this->freezeSecond();
        $response = $this->postJson($other.'/join')->assertOk()->assertJsonPath('user.village_id', 9)
            ->assertJsonPath('user.village.display_name', '平地')
            ->assertJsonPath('user.village.hex_id', '882e60eaa3fffff')
            ->assertJsonPath('user.village.latitude', 34.72)
            ->assertJsonPath('user.village.longitude', 135.52);
        $this->assertSame($this->getJson('/api/initial-data')->json(), $response->json());
        $this->assertEquals($joinedAt, $user->fresh()->village_joined_at);
        $this->travel(1)->minute();
        $this->postJson($other.'/join')->assertOk();
        $this->postJson($village.'/join')->assertConflict();
        $this->assertSame(9, $user->fresh()->village_id);
        $this->assertEquals($joinedAt, $user->fresh()->village_joined_at);
    }

    public function test_join_rechecks_terrain_permission_after_preview(): void
    {
        $user = User::create(['name' => 'test']);
        $this->actingAs($user);
        $village = '/api/villages/882e60eaa1fffff';
        $this->getJson($village)->assertOk()->assertJsonPath('can_join', true);

        foreach ([false, null] as $flag) {
            DB::table('terrains')->where('code', 'plain')->update(['is_developable' => $flag]);
            $this->postJson($village.'/join')->assertUnprocessable()->assertJsonPath('message', 'この村は入村できません');
            $this->assertNull($user->fresh()->village_id);
            $this->assertNull($user->fresh()->village_joined_at);
            $this->getJson($village)->assertOk()->assertJsonPath('name', '若葉村')->assertJsonPath('can_join', false);
        }

        DB::table('villages')->where('id', 8)->update(['is_developable' => true]);
        $this->getJson($village)->assertOk()->assertJsonPath('can_join', true);
        $this->postJson($village.'/join')->assertOk()->assertJsonPath('user.village_id', 8);
    }

    public function test_registered_villages_use_cell_overrides_and_include_tree_levels(): void
    {
        $this->actingAs(User::create(['name' => 'test']));
        DB::table('villages')->where('id', 8)->update(['is_developable' => false, 'can_pass' => false]);
        DB::table('villages')->where('id', 9)->update(['level' => 2]);

        $villages = collect($this->getJson('/api/get-registed-villages')->assertOk()->json())->keyBy('hex_id');
        $this->assertFalse($villages['882e60eaa1fffff']['is_developable']);
        $this->assertFalse($villages['882e60eaa1fffff']['can_pass']);
        $this->assertTrue($villages['882e60eaa3fffff']['is_developable']);
        $this->assertTrue($villages['882e60eaa3fffff']['can_pass']);
        $this->assertSame(2, $villages['882e60eaa3fffff']['level']);
        $this->postJson('/api/villages/882e60eaa1fffff/join')->assertUnprocessable();
    }

    public function test_world_village_list_filters_by_latitude_and_longitude(): void
    {
        $url = '/api/world/villages';
        DB::table('villages')->where('id', 8)->update(['level' => 3]);

        // 一覧はゲストにも返し、村の地形色と精霊樹に必要な項目を含める。
        $this->getJson($url.'?south=34.7&north=34.73&west=135.50&east=135.51')
            ->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.hex_id', '882e60eaa1fffff')
            ->assertJsonPath('0.terrain_color', '#aaccee')
            ->assertJsonPath('0.is_developable', true)
            ->assertJsonPath('0.level', 3);
        $this->getJson($url.'?south=34.72&north=34.73&west=135.50&east=135.53')
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.hex_id', '882e60eaa3fffff');
        $this->getJson($url.'?south=33&north=34&west=135&east=136')
            ->assertOk()->assertExactJson([]);
        $this->getJson($url)->assertUnprocessable()
            ->assertJsonValidationErrors(['south', 'north', 'west', 'east']);
        $this->getJson($url.'?south=36&north=34&west=135&east=181')->assertUnprocessable()
            ->assertJsonValidationErrors(['north', 'east']);
    }

    public function test_world_village_list_accepts_bounds_across_the_date_line(): void
    {
        DB::table('villages')->where('id', 8)->update(['longitude' => 179.5]);
        DB::table('villages')->where('id', 9)->update(['longitude' => -179.5]);
        DB::table('villages')->insert([
            'hex_id' => '882e60eaa5fffff', 'terrain_code' => 'plain', 'latitude' => 34.71, 'longitude' => 0,
        ]);

        $this->getJson('/api/world/villages?south=34&north=35&west=179&east=-179')
            ->assertOk()->assertJsonCount(2)
            ->assertJsonFragment(['hex_id' => '882e60eaa1fffff'])
            ->assertJsonFragment(['hex_id' => '882e60eaa3fffff']);
    }

    public function test_settings_editor_registers_and_deletes_a_village_with_its_neighbors(): void
    {
        $this->withoutVite();
        config(['settings.username' => 'test-admin', 'settings.password' => 'test-password']);
        DB::table('prefectures')->insert(['id' => 27, 'name' => '大阪府']);
        $headers = ['Authorization' => 'Basic '.base64_encode('test-admin:test-password')];

        $this->get('/settings/villages', $headers)->assertOk()
            ->assertViewHas('prefectures', fn ($items) => $items->first()->name === '大阪府')
            ->assertViewHas('terrains', fn ($items) => $items->first()->name === '平地');
        $hex = '882e60eaa5fffff';
        $otherHex = '882e60eaa1fffff';
        $payload = [
            'prefecture_id' => 27,
            'terrain_code' => 'plain',
            'villages' => [['hex_id' => $hex, 'latitude' => 34.7, 'longitude' => 135.5]],
            'neighbors' => [[$hex, $otherHex]],
        ];
        $url = '/settings/api/villages';
        $this->postJson($url, ['mode' => 'save'] + $payload, $headers)->assertOk()->assertJsonCount(3);
        $this->assertDatabaseHas('villages', ['hex_id' => $hex, 'prefecture_id' => 27]);
        $this->assertDatabaseHas('village_neighbors', ['hex_id' => $hex, 'neighbor_hex_id' => $otherHex]);
        $this->assertDatabaseHas('village_neighbors', ['hex_id' => $otherHex, 'neighbor_hex_id' => $hex]);
        $this->postJson($url, ['mode' => 'delete'] + $payload, $headers)->assertOk()->assertJsonCount(2);
        $this->assertDatabaseMissing('villages', ['hex_id' => $hex]);
        $this->assertDatabaseCount('village_neighbors', 0);
    }

    public function test_authentication_and_validation_are_required(): void
    {
        $this->postJson('/api/characters', [])->assertUnauthorized();
        $this->actingAs(User::create(['name' => 'test']));
        $this->postJson('/api/characters', ['name' => str_repeat('あ', 17), 'specialty' => 3])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'specialty']);
        $this->postJson('/api/characters', ['name' => '   ', 'specialty' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertDatabaseCount('characters', 0);
    }

    public function test_initial_data_reflects_committed_experience_for_each_curve(): void
    {
        Event::fake([ExperienceUpdated::class]);
        $this->actingAs(User::create(['name' => 'test']));
        $this->postJson('/api/villages/882e60eaa1fffff/join')->assertOk();
        $this->postJson('/api/characters', ['name' => 'こはる', 'specialty' => 1])
            ->assertOk();
        $character = Character::firstOrFail();
        $service = app(ExperienceService::class);
        $service->award($character, 250);
        $service->award(Village::findOrFail(8), 250);
        $this->getJson('/api/initial-data')->assertOk()
            ->assertJsonPath('user.village.display_name', '若葉村')
            ->assertJsonPath('characters.0.level', 2)->assertJsonPath('characters.0.exp_progress_percent', 50)
            ->assertJsonPath('user.village.level', 1)->assertJsonPath('user.village.exp_progress_percent', 50);
        Event::assertDispatchedTimes(ExperienceUpdated::class, 2);
        Event::assertDispatched(ExperienceUpdated::class, fn ($event) =>
            $event->broadcastOn()->name === 'private-progress.user.'.$character->user_id);
        Event::assertDispatched(ExperienceUpdated::class, fn ($event) =>
            $event->broadcastOn()->name === 'private-progress.village.8');
        $service->award($character, 100);
        $this->getJson('/api/initial-data')->assertJsonPath('characters.0.level', 3)
            ->assertJsonPath('characters.0.exp_progress_percent', 0);
        $service->award($character, 1000000);
        $this->getJson('/api/initial-data')->assertJsonPath('characters.0.level', 30)
            ->assertJsonPath('characters.0.exp_progress_percent', 100);

        // 目標達成側の外側のトランザクションが取り消されたら、保存も通知も取り消す。
        $village = Village::findOrFail(8);
        DB::beginTransaction();
        try {
            $service->award($village, 350);
        } finally {
            DB::rollBack();
        }
        Event::assertDispatchedTimes(ExperienceUpdated::class, 4);
        $this->assertSame(250, $village->refresh()->exp);
        $service->award($village, 350);
        $this->getJson('/api/initial-data')->assertJsonPath('user.village.exp_progress_percent', 16.66);
        $service->award($village, 1000000);
        $this->getJson('/api/initial-data')->assertJsonPath('user.village.level', 100)
            ->assertJsonPath('user.village.exp_progress_percent', 100);
    }

    public function test_character_names_follow_the_allowed_character_rules(): void
    {
        $this->actingAs(User::create(['name' => 'test']));
        $this->postJson('/api/villages/882e60eaa1fffff/join')->assertOk();
        foreach (['0', '１２３', ' 1２3 ', '١٢٣'] as $name) {
            $this->postJson('/api/characters', ['name' => $name, 'specialty' => 1])
                ->assertUnprocessable()->assertJsonPath('errors.name.0', '数字だけの名前は使えません。');
        }
        $this->assertDatabaseCount('characters', 0);

        foreach (['[GM]', '[GM]はち', 'はち[GM]', '妖精🌸'] as $name) {
            $this->postJson('/api/characters', ['name' => $name, 'specialty' => 1])
                ->assertUnprocessable()->assertJsonPath('errors.name.0', '名前に記号・絵文字・空白は使用できません。');
        }

        foreach (['Hivee123', '小春２', 'ハイビー', 'こはる', '하이비', 'GMはち'] as $name) {
            $this->actingAs(User::create(['name' => $name]));
            $this->postJson('/api/villages/882e60eaa1fffff/join')->assertOk();
            $this->postJson('/api/characters', ['name' => $name, 'specialty' => 1])
                ->assertOk()->assertJsonPath('characters.0.name', $name);
        }
    }
}

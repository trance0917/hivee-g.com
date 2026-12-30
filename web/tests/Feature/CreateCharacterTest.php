<?php

namespace Tests\Feature;

use App\Events\ChatRoomsChanged;
use App\Events\ExperienceUpdated;
use App\Models\Character;
use App\Models\User;
use App\Models\Village;
use App\Services\ExperienceService;
use App\Services\TerrainPublisher;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialUser;
use Tests\TestCase;

class CreateCharacterTest extends TestCase
{
    // 初回の入村と開村の両方で、同じ初期データと村選択の検証用スキーマを使う。
    use VillageFoundingScenarios;
    use VillageSuccessionScenarios;

    protected function setUp(): void
    {
        parent::setUp();
        if ($socket = getenv('VILLAGE_NAMING_TEST_SOCKET')) {
            $this->assertMatchesRegularExpression('~^/tmp/hivee-village-mysql\.[A-Za-z0-9]+/mysql\.sock$~D', $socket);
            config(['database.default' => 'mysql', 'database.connections.mysql.unix_socket' => $socket,
                'database.connections.mysql.database' => 'village_naming_test', 'database.connections.mysql.username' => 'root',
                'database.connections.mysql.password' => '', 'database.connections.mysql.url' => null]);
        }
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
            $table->boolean('village_naming_pending')->default(false);
            $table->string('avatar')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        (require database_path('migrations/2026_11_26_000000_add_village_joined_at_to_users_table.php'))->up();
        (require database_path('migrations/2026_12_10_020000_guard_active_login_emails.php'))->up();
        (require database_path('migrations/2026_12_10_030000_track_profile_changes.php'))->up();
        // 本人の初期データに自己紹介が含まれるため、本番と同じ列定義で確認する。
        (require database_path('migrations/2026_12_19_020000_add_bio_to_users.php'))->up();
        // 音設定はログイン直後から初期データに含める。未回答のNULLも実際の差分migrationで確認する。
        (require database_path('migrations/2026_12_25_230000_add_audio_preferences_to_users.php'))->up();
        // 本人と妖精の移籍経路を初期データで照合する。
        (require database_path('migrations/2026_12_26_050000_add_village_journey_to_users.php'))->up();
        // 村名のフォールバックと初期滞在村を、異なる2つのセルで検証する。
        Schema::create('terrains', function (Blueprint $table) {
            $table->integer('sort_order')->default(0);
            $table->string('code')->primary();
            $table->string('name');
            $table->boolean('is_developable')->nullable();
            $table->boolean('can_pass')->default(true);
            $table->decimal('movement_cost', 4, 2)->default(1);
            $table->string('color')->default('#aaccee');
            // 村の土地にできるかは入村可否と別の地形既定値を持つ。
            $table->boolean('is_territory_eligible')->default(true);
            $table->timestamps();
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
            $table->boolean('has_had_residents')->default(false);
            $table->string('name')->nullable();
            $table->string('terrain_code');
            $table->unsignedInteger('prefecture_id')->nullable();
            $table->boolean('is_territory_eligible')->nullable();
            $table->unsignedBigInteger('center_village_id')->nullable();
            $table->unsignedBigInteger('mayor_user_id')->nullable();
            $table->timestamp('founded_at')->nullable();
            $table->boolean('is_developable')->nullable();
            $table->boolean('can_pass')->nullable();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->timestamps();
        });
        DB::table('terrains')->insert(['code' => 'plain', 'name' => '平地', 'is_developable' => true]);
        (require database_path('migrations/2026_10_13_233548_create_notifications_table.php'))->up();
        DB::table('villages')->insert([
            ['id' => 8, 'hex_id' => '882e60eaa1fffff', 'name' => '若葉村', 'terrain_code' => 'plain', 'latitude' => 34.71, 'longitude' => 135.51],
            ['id' => 9, 'hex_id' => '882e60eaa3fffff', 'name' => null, 'terrain_code' => 'plain', 'latitude' => 34.72, 'longitude' => 135.52],
        ]);
        (require database_path('migrations/2026_12_07_030000_track_village_name_changes.php'))->up();
        (require database_path('migrations/2026_12_10_040000_add_flag_to_villages.php'))->up();
        (require database_path('migrations/2026_12_21_010000_schedule_village_disbandment.php'))->up();
        // 募集メッセージの未設定・更新・廃村は実際の差分を適用した村で確認する。
        (require database_path('migrations/2026_12_26_080000_add_recruitment_message_to_villages.php'))->up();
        (require database_path('migrations/2026_12_27_070000_add_policy_message_to_villages.php'))->up();
        // 初回入村と移籍の従来ケースは、どちらも開村済みの中心を指す。廃村期限は最後の退村時に設定する。
        DB::table('villages')->update(['center_village_id' => DB::raw('id')]);
        // 駐屯移動は本人と所属村それぞれの狩場熟練度を参照する。
        foreach (['user_hunting_masteries' => 'user_id', 'village_hunting_masteries' => 'home_id'] as $table => $owner) {
            Schema::create($table, function (Blueprint $t) use ($owner) {
                $t->unsignedBigInteger($owner);
                $t->unsignedBigInteger('target_id');
                $t->unsignedSmallInteger('mastery_bps')->default(0);
                $t->primary([$owner, 'target_id']);
            });
        }
        // 村長の自動継承は村民手帳と同じ貢献度を参照する。
        Schema::create('village_mastery_contributions', function (Blueprint $table) {
            $table->unsignedBigInteger('home_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('contribution_bps')->default(0);
            $table->primary(['home_id', 'user_id']);
        });
        Schema::create('characters', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('level')->default(1);
            $table->unsignedBigInteger('exp')->default(0);
            $table->foreignId('user_id')->constrained();
            $table->unsignedBigInteger('harvest_expedition_id')->nullable();
            // 討伐参加者も駐屯人数から除外する。
            $table->unsignedBigInteger('boss_sortie_id')->nullable();
            $table->unsignedTinyInteger('slot');
            $table->string('name');
            $table->unsignedTinyInteger('specialty');
            $table->foreignId('village_id')->constrained('villages');
            $table->string('avatar')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'slot']);
        });
        (require database_path('migrations/2026_12_02_020000_add_travel_to_characters.php'))->up();
        (require database_path('migrations/2026_12_02_030000_add_travel_path_to_characters.php'))->up();
        (require database_path('migrations/2026_12_05_040000_add_stationed_at_to_characters.php'))->up();
        Schema::create('character_items', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('character_id'); $t->unsignedInteger('item_id'); $t->unsignedInteger('quantity');
        });
        Schema::create('equipment_instances', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('user_id'); $t->unsignedInteger('carrier_id')->nullable();
            // 初期データの重量集計では運搬中の装備も品目に結び付ける。
            $t->unsignedInteger('item_id')->default(1);
        });
        (require database_path('migrations/2026_11_30_010000_create_item_categories_table.php'))->up();
        (require database_path('migrations/2026_11_30_010001_create_items_table.php'))->up();
        Schema::create('character_equipment', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('item_id'); $t->unsignedBigInteger('character_id'); $t->string('slot_code');
        });
    }

    public function test_audio_preferences_survive_profile_setup_and_another_login(): void
    {
        $url = '/api/world/settings/audio';
        $owner = (new User(['name' => '']))->forceFill(['text_id' => null]);
        $owner->save();
        $identity = ['expected_user_id' => $owner->id];
        $off = ['bgm' => false, 'effects' => false];
        $music = ['bgm' => true, 'effects' => false];

        // SNSのプロフィール入力前でも選択でき、両方OFFは未回答と区別する。
        $this->actingAs($owner)->getJson('/api/initial-data')->assertOk()
            ->assertJsonPath('user.id', $owner->id)->assertJsonPath('user.profile_setup_required', true)
            ->assertJsonStructure(['user' => ['audio_preferences']])->assertJsonPath('user.audio_preferences', null);
        $this->putJson($url, $identity + $off + ['initial' => true])->assertOk()
            ->assertExactJson(['user_id' => $owner->id, 'audio_preferences' => $off]);
        $this->postJson('/api/profile/setup', ['name' => '花子', 'text_id' => 'hana_123'])->assertOk()
            ->assertJsonPath('user.audio_preferences', $off);

        // 別端末に残っていた初回画面の回答は拒否し、明示的な設定変更だけを受け付ける。
        $this->putJson($url, $identity + $music + ['initial' => true])->assertConflict()
            ->assertExactJson(['user_id' => $owner->id, 'audio_preferences' => $off]);
        $this->assertSame($off, $owner->fresh()->audio_preferences);
        $this->putJson($url, $identity + $music)->assertOk()
            ->assertExactJson(['user_id' => $owner->id, 'audio_preferences' => $music]);
        $this->assertArrayNotHasKey('audio_preferences', $owner->fresh()->toArray());
        $this->actingAs($owner->fresh())->getJson('/api/initial-data')->assertOk()
            ->assertJsonPath('user.audio_preferences', $music);
        $this->putJson($url, $identity + ['bgm' => false, 'effects' => true])->assertOk();
        $this->getJson('/api/initial-data')->assertJsonPath('user.audio_preferences.bgm', false)
            ->assertJsonPath('user.audio_preferences.effects', true);
    }

    public function test_audio_preferences_reject_guests_account_switches_and_ambiguous_answers(): void
    {
        $url = '/api/world/settings/audio';
        $owner = User::create(['name' => '春']);
        $other = User::create(['name' => '秋']);
        $choices = ['bgm' => true, 'effects' => true];
        $payload = ['expected_user_id' => $owner->id] + $choices;

        // 他アカウントの画面が残っていても、認証中の本人・画面の持ち主のどちらにも書き込まない。
        $this->putJson($url, $payload)->assertUnauthorized();
        $this->actingAs($other)->putJson($url, $payload)->assertForbidden();
        $this->actingAs($owner)->putJson($url, $choices)->assertUnprocessable()->assertJsonValidationErrors('expected_user_id');
        $this->putJson($url, ['expected_user_id' => (string) $owner->id] + $choices)
            ->assertUnprocessable()->assertJsonValidationErrors('expected_user_id');
        $this->putJson($url, ['expected_user_id' => $owner->id])->assertUnprocessable()->assertJsonValidationErrors(['bgm', 'effects']);
        $this->putJson($url, ['bgm' => 'false', 'effects' => 1, 'initial' => 'true'] + $payload)
            ->assertUnprocessable()->assertJsonValidationErrors(['bgm', 'effects', 'initial']);
        $this->assertNull($owner->fresh()->audio_preferences);
        $this->assertNull($other->fresh()->audio_preferences);

        // 余分なユーザーIDには依存せず、本人の音設定だけを変更する。
        $this->putJson($url, $payload + ['user_id' => $other->id])->assertOk();
        $this->assertSame($choices, $owner->fresh()->audio_preferences);
        $this->actingAs($other)->getJson('/api/initial-data')->assertOk()->assertJsonPath('user.audio_preferences', null);

        // 形式が崩れた設定では初回選択が409で止まらず、両方OFFで保存し直せる。
        $other->audio_preferences = ['bgm' => 'true', 'effects' => true];
        $other->save();
        $this->putJson($url, ['expected_user_id' => $other->id, 'initial' => true, 'bgm' => false, 'effects' => false])
            ->assertOk()->assertJsonPath('audio_preferences', ['bgm' => false, 'effects' => false]);
    }

    public function test_first_social_login_requires_profile_setup_and_can_resume_before_joining(): void
    {
        (require database_path('migrations/2026_10_13_231000_create_user_social_accounts_table.php'))->up();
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
        $this->post('/logout')->assertRedirect('/');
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
        $this->post('/logout')->assertRedirect('/');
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
        $provider->shouldReceive('user')->andReturn((new SocialUser)->setRaw(['email_verified' => true])->map([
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
        $preview = '/api/villages/882e60eaa3fffff?with_stationed_preview=1';
        // 駐屯一覧用の妖精も、保存Lvと実際の到達EXPをそろえる。
        DB::table('characters')->where('user_id', $user->id)->update(['level' => 41, 'exp' => config('progression.character.41')]);
        $this->getJson($preview)->assertOk()->assertJsonCount(2, 'stationed_preview')
            ->assertJsonPath('stationed_preview.0.level', 41)->assertJsonPath('stationed_preview.1.level', 1)
            ->assertJsonPath('stationed_preview.0.specialty', 1)->assertJsonPath('stationed_preview.1.specialty', 2);
        DB::table('characters')->where('user_id', $user->id)->update(['destination_village_id' => 8]);
        $this->getJson($preview)->assertOk()->assertJsonCount(1, 'stationed_preview')
            ->assertJsonPath('stationed_preview.0.specialty', 2);
    }

    private function createHarvestPreviewTables(): void
    {
        foreach ([
            '2026_11_30_010002_create_terrain_harvest_items_table',
            '2026_12_01_010003_move_epic_items_into_terrain_harvest_items',
            '2026_12_02_010000_create_village_special_drop_tables',
            '2026_12_02_010001_create_village_special_drop_items',
            '2026_12_01_010000_add_description_to_items',
            '2026_12_08_010000_create_user_harvest_collection',
            '2026_12_08_010000_register_village_collectibles',
            // 村の詳細・地図ではGPS側の在庫も参照する。
            '2026_12_16_110000_create_village_gps_drops',
            // 遠征確定で探索する共通の宝箱。
            '2026_12_20_040000_create_treasure_chests',
        ] as $migration) {
            (require database_path("migrations/{$migration}.php"))->up();
        }
    }

    public function test_paid_fairy_survives_reload_and_only_enters_gameplay_after_its_owner_finishes_selection(): void
    {
        $owner = User::create(['name' => '春']);
        $this->actingAs($owner)->postJson('/api/villages/882e60eaa1fffff/join')->assertOk();
        $this->postJson('/api/characters', ['name' => '若葉', 'specialty' => 1])->assertOk();
        $this->createHarvestPreviewTables();
        (require database_path('migrations/2026_12_05_020000_create_shop_transactions.php'))->up();
        // 注文と同じテスト用DBで期限・充当先も追う。
        (require database_path('migrations/2026_12_20_030000_add_shop_settlement.php'))->up();
        (require database_path('migrations/2026_12_07_090000_create_shop_gachas.php'))->up();
        (require database_path('migrations/2026_12_05_030000_allow_pending_fairy_selection.php'))->up();
        // テスト時に開発環境のStripe設定を引き継がない。
        config(['shop.mock_payments' => true, 'shop.stripe.enabled' => false, 'shop.stripe.sandbox_catalog_from' => null]);
        $this->postJson('/api/shop/orders', ['reference' => (string) \Illuminate\Support\Str::uuid(), 'kind' => 'topup', 'code' => '1000', 'quantity' => 1])->assertOk();
        $purchase = ['reference' => (string) \Illuminate\Support\Str::uuid(), 'kind' => 'fairy', 'code' => 'fairy-slot-2', 'quantity' => 1, 'unit_coins' => 600];
        $id = $this->postJson('/api/shop/orders', $purchase)->assertOk()->assertJsonPath('pending_character.slot', 2)->json('pending_character.id');
        $this->getJson('/api/initial-data')->assertOk()->assertJsonPath('pending_character.id', $id)->assertJsonCount(1, 'characters');
        $this->getJson('/api/villages/882e60eaa1fffff')->assertOk()->assertJsonPath('stationed_characters_count', 1);
        $this->getJson('/api/villages/882e60eaa1fffff/fairies')->assertOk()->assertJsonCount(1, 'data');
        $this->assertNull(Character::findOrFail($id)->stationed_at);
        $this->getJson("/api/characters/$id/harvest")->assertNotFound();
        // 未選択の購入枠を画像変更APIから操作できない。
        $this->postJson("/api/world/settings/fairies/$id/avatar")->assertNotFound();
        $this->deleteJson("/api/world/settings/fairies/$id/avatar")->assertNotFound();
        $setup = ['character_id' => $id, 'name' => '小春', 'specialty' => 2];
        $this->postJson('/api/characters', array_replace($setup, ['name' => '123']))->assertUnprocessable();
        $this->actingAs(User::create(['name' => '秋']))->postJson('/api/characters', $setup)->assertNotFound();
        $this->actingAs($owner)->postJson('/api/characters', $setup)->assertOk()->assertJsonPath('pending_character', null)
            ->assertJsonPath('characters.1.name', '小春')->assertJsonPath('characters.1.id', $id)->assertJsonPath('characters.1.village_id', 8);
        $this->postJson('/api/characters', array_replace($setup, ['name' => '変更']))->assertOk()->assertJsonPath('characters.1.name', '小春');
        $this->assertNotNull(Character::findOrFail($id)->stationed_at);
        $this->getJson('/api/villages/882e60eaa1fffff/fairies')->assertOk()->assertJsonCount(2, 'data');
        $this->postJson('/api/shop/orders', $purchase)->assertOk()->assertJsonPath('pending_character', null);
        $this->getJson('/api/initial-data')->assertOk()->assertJsonPath('pending_character', null)->assertJsonCount(2, 'characters');
        $this->assertDatabaseCount('shop_coin_entries', 2);
    }

    public function test_village_harvest_preview_lists_only_its_terrain_in_rarity_then_specialty_order(): void
    {
        $this->createHarvestPreviewTables();
        // 品目の表示グレードと地形・村の抽選枠は別物。駐屯不可のセルでも収穫候補を参照できる。
        Schema::table('items', fn (Blueprint $table) => $table->string('rarity')->default('normal'));
        DB::table('villages')->where('id', 8)->update(['is_developable' => false]);

        DB::table('terrains')->insert(['code' => 'farmland', 'name' => '農地']);
        DB::table('villages')->where('id', 9)->update(['terrain_code' => 'farmland']);
        $category = DB::table('item_categories')->insertGetId(['code' => 'harvest', 'name' => '収穫物']);
        // 登録順で表示してしまうと、エピックが先頭になり狩猟・採集も逆になるデータ。
        foreach ([
            ['windbound_susuki', '風結びのススキ', 'epic', null],
            ['four_leaf_clover', '四つ葉のクローバー', 'super_rare', 2],
            ['pheasant_tail', 'キジの尾羽', 'super_rare', 1],
            ['akebi', 'アケビ', 'rare', 2],
            ['hare_fur', 'ノウサギの毛束', 'rare', 1],
            ['mugwort', 'ヨモギ', 'normal', 2],
            ['locust', 'トノサマバッタ', 'normal', 1],
        ] as [$code, $name, $rarity, $specialty]) {
            $item = DB::table('items')->insertGetId(['code' => $code, 'name' => $name, 'category_id' => $category]);
            DB::table('terrain_harvest_items')->insert(['terrain_code' => 'plain', 'item_id' => $item, 'rarity' => $rarity, 'specialty' => $specialty]);
        }

        $this->actingAs(User::create(['name' => 'test']));
        $plain = '/api/villages/882e60eaa1fffff';
        $this->getJson($plain)->assertOk()->assertJsonMissingPath('harvest_items');
        $unknown = $this->getJson($plain.'?with_harvest_items=true')->assertOk()->assertJsonCount(7, 'harvest_items');
        foreach ($unknown->json('harvest_items') as $slot) {
            foreach (['name', 'code', 'unit_weight', 'category_code', 'description'] as $field) {
                $this->assertArrayNotHasKey($field, $slot);
            }
        }
        foreach (DB::table('items')->pluck('id') as $itemId) {
            DB::table('user_harvest_collection')->insert(['user_id' => auth()->id(), 'item_id' => $itemId, 'harvested_quantity' => 1]);
        }
        $response = $this->getJson($plain.'?with_harvest_items=true')->assertOk()
            ->assertJsonPath('harvest_items.0.name', 'トノサマバッタ')->assertJsonPath('harvest_items.0.category_code', 'harvest')
            ->assertJsonPath('harvest_items.0.specialty', 1)->assertJsonPath('harvest_items.6.specialty', null)
            ->assertJsonPath('harvest_items.6.rarity', 'epic');
        $this->assertSame(['locust', 'mugwort', 'hare_fur', 'akebi', 'pheasant_tail', 'four_leaf_clover', 'windbound_susuki'],
            array_column($response->json('harvest_items'), 'code'));
        $this->getJson('/api/villages/882e60eaa3fffff?with_harvest_items=true')->assertOk()->assertJsonPath('harvest_items', []);
    }

    public function test_harvest_preview_appends_available_special_items_only_for_the_selected_village(): void
    {
        $this->createHarvestPreviewTables();
        $this->actingAs(User::create(['name' => 'test']));
        // 同じ地形の2村。片方は特別レアを停止しており、もう片方には品切れの配置がある。
        DB::table('village_special_drop_tables')->insert([
            ['village_id' => 8, 'normal_rate_bps' => 1000, 'rare_rate_bps' => 100],
            ['village_id' => 9, 'normal_rate_bps' => 1000, 'rare_rate_bps' => 0],
        ]);
        $equipment = DB::table('item_categories')->insertGetId(['code' => 'equipment', 'name' => '装備品']);
        $food = DB::table('item_categories')->insertGetId(['code' => 'harvest', 'name' => '収穫物']);
        $rice = DB::table('items')->insertGetId(['code' => 'rice', 'name' => '米', 'category_id' => $food]);
        $ring = DB::table('items')->insertGetId(['code' => 'ring', 'name' => '指輪', 'category_id' => $equipment]);
        DB::table('terrain_harvest_items')->insert(['terrain_code' => 'plain', 'item_id' => $rice, 'specialty' => 2, 'rarity' => 'normal']);

        foreach ([
            [8, $ring, 'rare', 1], [8, $rice, 'normal', 2], [8, $ring, 'normal', 1], [8, $rice, 'rare', 0],
            [9, $ring, 'rare', 1], [9, $ring, 'normal', 1],
        ] as [$village, $item, $rarity, $remaining]) {
            DB::table('village_special_drop_items')->insert([
                'village_id' => $village, 'item_id' => $item, 'rarity' => $rarity,
                'initial_quantity' => 2, 'remaining_quantity' => $remaining,
            ]);
        }
        DB::table('terrain_harvest_items')->insert(['terrain_code' => 'plain', 'item_id' => $ring, 'specialty' => null, 'rarity' => 'epic']);
        $items = $this->getJson('/api/villages/882e60eaa1fffff?with_harvest_items=true')->assertOk()->json('harvest_items');
        $this->assertArrayNotHasKey('code', $items[0]);
        $this->assertArrayNotHasKey('code', $items[1]);
        $this->assertSame(['rice', 'ring', 'ring'], array_column($items, 'code'));
        $this->assertSame(10, $items[3]['unit_weight']);
        $this->assertSame(['terrain', 'terrain', 'village', 'village', 'village'], array_column($items, 'source'));
        $this->assertSame(['normal', 'epic', 'normal', 'normal', 'rare'], array_column($items, 'rarity'));
        $this->assertSame('equipment', $items[3]['category_code']);
        $this->assertNull($items[3]['specialty']);
        $this->getJson('/api/villages/882e60eaa3fffff?with_harvest_items=true')->assertOk()
            ->assertJsonCount(3, 'harvest_items')->assertJsonPath('harvest_items.2.name', '指輪')
            ->assertJsonPath('harvest_items.2.rarity', 'normal');

        $mapUrl = '/api/world/villages?south=34.70&north=34.73&west=135.50&east=135.53';
        $flags = collect($this->getJson($mapUrl)->assertOk()->json())->pluck('has_village_items', 'hex_id');
        $this->assertTrue($flags['882e60eaa1fffff']);
        $this->assertTrue($flags['882e60eaa3fffff']);
        // レアの在庫はあるが当選率が0。ノーマルを取り尽くすと村9の目印だけ消える。
        DB::table('village_special_drop_items')->where(['village_id' => 9, 'rarity' => 'normal'])->update(['remaining_quantity' => 0]);
        $flags = collect($this->getJson($mapUrl)->assertOk()->json())->pluck('has_village_items', 'hex_id');
        $this->assertFalse($flags['882e60eaa3fffff']);
        $this->assertTrue($flags['882e60eaa1fffff']);

        // 現地限定の在庫でも目印を出し、両方で取れる同じ枠の品は1回だけ掲載する。
        foreach ([8, 9] as $village) {
            DB::table('village_gps_drop_tables')->insert([
                'village_id' => $village, 'normal_rate_bps' => 10000, 'rare_rate_bps' => 0,
            ]);
            DB::table('village_gps_drop_items')->insert([
                'village_id' => $village, 'item_id' => $ring, 'rarity' => 'normal',
                'initial_quantity' => 1, 'remaining_quantity' => 1,
            ]);
        }
        $flags = collect($this->getJson($mapUrl)->assertOk()->json())->pluck('has_village_items', 'hex_id');
        $this->assertTrue($flags['882e60eaa3fffff']);
        $this->getJson('/api/villages/882e60eaa1fffff?with_harvest_items=true')->assertOk()
            ->assertJsonCount(5, 'harvest_items')->assertJsonPath('harvest_items.3.harvest_method', 'both');
        $this->getJson('/api/villages/882e60eaa3fffff?with_harvest_items=true')->assertOk()
            ->assertJsonCount(3, 'harvest_items')->assertJsonPath('harvest_items.2.harvest_method', 'gps');
    }

    public function test_village_unique_demo_seed_can_be_repeated_without_refilling_stock(): void
    {
        $this->createHarvestPreviewTables();
        DB::table('item_categories')->insert(['code' => 'other', 'name' => 'その他']);
        DB::table('villages')->where('id', 8)->update(['hex_id' => '882e6105e1fffff']);
        DB::table('villages')->where('id', 9)->update(['hex_id' => '882e61053bfffff']);
        $this->seed(\Database\Seeders\VillageUniqueItemDemoSeeder::class);
        $stock = DB::table('village_special_drop_items');
        $this->assertSame(1, (clone $stock)->where('village_id', 8)->count());
        $this->assertSame(2, (clone $stock)->where('village_id', 9)->count());
        (clone $stock)->where('rarity', 'rare')->update(['remaining_quantity' => 0]);
        $this->seed(\Database\Seeders\VillageUniqueItemDemoSeeder::class);
        $this->assertDatabaseCount('village_special_drop_items', 3);
        $this->assertDatabaseHas('village_special_drop_items', ['village_id' => 9, 'rarity' => 'rare', 'remaining_quantity' => 0]);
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

    public function test_only_the_first_resident_can_name_an_unnamed_village_once(): void
    {
        $village = '/api/villages/882e60eaa3fffff';
        $first = User::create(['name' => '最初']);
        $second = User::create(['name' => '二番目']);
        $this->actingAs($first)->postJson($village.'/join')->assertOk()->assertJsonPath('user.village_naming_pending', true);
        $this->actingAs($second)->postJson($village.'/join')->assertOk()->assertJsonPath('user.village_naming_pending', false);
        $this->putJson($village.'/name', ['decision' => 'skip'])->assertConflict();
        $this->putJson($village.'/name', ['decision' => 'name', 'name' => '先取り'])->assertForbidden();
        $this->actingAs($first)->getJson('/api/initial-data')->assertOk()->assertJsonPath('user.village_naming_pending', true);
        $this->putJson($village.'/name', ['decision' => 'name', 'name' => str_repeat('村', 33)])->assertUnprocessable();
        $this->putJson($village.'/name', ['decision' => 'name', 'name' => '　'])->assertUnprocessable();
        $this->putJson($village.'/name', ['decision' => 'name', 'name' => 'あさぎ村'])->assertOk()
            ->assertJsonPath('user.village.display_name', 'あさぎ村')->assertJsonPath('user.village_naming_pending', false);
        $this->putJson($village.'/name', ['decision' => 'name', 'name' => '別名'])->assertConflict();
        $first->delete();
        $second->delete();
        $this->actingAs(User::create(['name' => '次の住民']))->postJson($village.'/join')->assertOk()
            ->assertJsonPath('user.village.display_name', 'あさぎ村')->assertJsonPath('user.village_naming_pending', false);
    }

    public function test_skipping_consumes_the_invitation_even_after_the_last_resident_transfers(): void
    {
        $this->connectTransferVillages();
        (require database_path('migrations/2026_12_05_070000_add_village_transfer_state_to_users.php'))->up();
        $village = '/api/villages/882e60eaa3fffff';
        $other = '/api/villages/882e60eaa1fffff';
        $this->actingAs(User::create(['name' => '最初']))->postJson($village.'/join')->assertOk();
        $this->putJson($village.'/name', ['decision' => 'skip'])->assertOk()->assertJsonPath('user.village_naming_pending', false);
        $this->postJson($village.'/join')->assertOk()->assertJsonPath('user.village_naming_pending', false);
        $quote = $this->getJson($other.'/transfer')->assertOk()->json();
        $this->postJson($other.'/transfer', $quote + ['reference' => (string) \Illuminate\Support\Str::uuid()])
            ->assertOk()->assertJsonPath('user.village_naming_pending', false);
        $this->actingAs(User::create(['name' => '新入村者']))->postJson($village.'/join')->assertOk()
            ->assertJsonPath('user.village.display_name', '平地')->assertJsonPath('user.village_naming_pending', false);
        $this->assertDatabaseHas('villages', ['id' => 9, 'has_had_residents' => true, 'name' => null]);
    }

    public function test_residents_can_name_after_skip_and_rename_only_after_both_deadlines(): void
    {
        Event::fake([\App\Events\WorldNotificationCreated::class, \App\Events\ChatMessage::class, ExperienceUpdated::class]);
        $url = '/api/villages/882e60eaa3fffff';
        $at = $this->freezeSecond();
        $founder = User::create(['name' => '先住']);
        $this->assertEqualsWithDelta($at->copy()->subDays(30)->timestamp, Village::findOrFail(8)->name_changed_at->timestamp, 5);
        $this->assertNull(Village::findOrFail(9)->name_changed_at);
        $editor = User::create(['name' => '村民']);
        $outsider = User::create(['name' => '別村']);
        $this->actingAs($outsider)->postJson('/api/villages/882e60eaa1fffff/join')->assertOk();
        $this->actingAs($founder)->postJson($url.'/join')->assertOk();
        $this->putJson($url.'/name', ['decision' => 'skip'])->assertOk();
        $this->actingAs($editor)->postJson($url.'/join')->assertOk()->assertJsonPath('user.village_naming_pending', false);
        $this->actingAs($editor->fresh())->getJson($url)->assertJsonPath('naming_action', 'name');
        $this->putJson($url.'/name', ['decision' => 'name', 'name' => '木の村'])->assertOk();
        $this->actingAs($founder)->putJson($url.'/name', ['decision' => 'name', 'name' => '風の村'])->assertConflict();
        $change = ['decision' => 'rename', 'name' => '風の村', 'version' => $at->timestamp];
        $this->travelTo($at->copy()->addDays(30)->subSecond());
        $this->actingAs($editor)->putJson($url.'/name', $change)->assertForbidden();
        $this->travel(1)->second();
        $this->actingAs($outsider)->putJson($url.'/name', $change)->assertConflict();
        $newcomer = User::create(['name' => '新入']);
        $this->actingAs($newcomer)->postJson($url.'/join')->assertOk();
        $this->putJson($url.'/name', $change)->assertForbidden();
        $this->actingAs($founder->fresh())->getJson($url)->assertJsonPath('naming_action', 'rename');
        $this->putJson($url.'/name', $change)->assertOk()->assertJsonPath('user.village.display_name', '風の村');
        $this->actingAs($editor)->putJson($url.'/name', $change)->assertConflict();
        $this->putJson($url.'/name', ['decision' => 'rename', 'name' => '水の村', 'version' => now()->timestamp])->assertForbidden();
        $this->assertDatabaseCount('notifications', 5);
        $this->assertDatabaseMissing('notifications', ['user_id' => $outsider->id]);
        $this->assertDatabaseHas('notifications', ['user_id' => $newcomer->id, 'value' => '先住さんが村名を「木の村」から「風の村」に変更しました。']);
        Event::assertDispatchedTimes(\App\Events\WorldNotificationCreated::class, 5);
        Event::assertNotDispatched(\App\Events\ChatMessage::class);
    }

    public function test_village_rename_waits_fourteen_full_days_for_an_established_resident(): void
    {
        Event::fake();
        $at = $this->freezeSecond();
        $village = Village::findOrFail(8);
        $village->forceFill(['name_changed_at' => $at])->save();
        $resident = User::create(['name' => '村民']);
        $resident->forceFill(['village_id' => 8, 'village_joined_at' => $at->copy()->subDays(30)])->save();
        $url = '/api/villages/'.$village->hex_id.'/name';
        $change = ['decision' => 'rename', 'version' => $at->timestamp, 'name' => '光の村'];
        $this->travelTo($at->copy()->addDays(14)->subSecond());
        $this->actingAs($resident)->putJson($url, $change)->assertForbidden();
        $this->travel(1)->second();
        $this->putJson($url, $change)->assertOk();
        $this->assertSame('光の村', $village->fresh()->name);
    }

    public function test_only_the_current_mayor_can_edit_recruitment_and_it_never_closes_membership(): void
    {
        $this->prepareLand();
        $url = '/api/villages/'.self::CENTER_A;
        $outer = '/api/villages/'.self::RING_A[0];
        $edit = $url.'/recruitment';
        $message = str_repeat('🌱', 100);
        $input = ['message' => $message, 'previous_message' => null, 'recruiting' => false];
        $this->putJson($edit, $input)->assertUnauthorized();
        $mayor = User::create(['name' => '村長']);
        $version = $this->actingAs($mayor)->getJson($url.'/selection')->assertOk()->json('version');
        $this->postJson($url.'/found', compact('version'))->assertOk();

        // 保存できる上限は日本語・絵文字とも100文字。周辺のマスには独自の募集文を持たせない。
        $this->putJson($outer.'/recruitment', $input)->assertForbidden();
        $this->putJson($edit, ['message' => $message.'あ'] + $input)->assertUnprocessable()->assertJsonValidationErrors('message');
        $this->putJson($edit, ['message' => "歓迎\u{202E}"] + $input)->assertUnprocessable()->assertJsonValidationErrors('message');
        $at = $this->freezeSecond()->toISOString();
        $this->putJson($edit, $input)->assertOk()->assertJsonPath('recruitment_message', $message)
            ->assertJsonPath('recruitment_updated_at', $at);
        $this->travel(1)->minute();
        $this->putJson($edit, $input)->assertOk()->assertJsonPath('recruitment_updated_at', $at);
        $this->putJson($edit, ['message' => '古い画面'] + $input)->assertConflict();

        // 入村前から村長の案内を読める。停止フラグを送信されても入村は可能。
        $visitor = User::create(['name' => '新しい人']);
        $this->actingAs($visitor);
        $clear = ['message' => '   ', 'previous_message' => $message];
        $this->putJson($edit, $clear)->assertForbidden();
        foreach ([$url, $outer, $outer.'/selection'] as $path) {
            $this->getJson($path)->assertOk()->assertJsonPath('recruitment_message', $message)
                ->assertJsonPath('recruitment_updated_at', $at);
        }
        $this->postJson($url.'/join')->assertOk();
        $this->putJson($edit, $clear)->assertForbidden();

        // 交代時に本文は残し、次の村長だけが変更・削除できる。
        $mayor->fresh()->village->update(['mayor_user_id' => $visitor->id]);
        $this->actingAs($mayor->fresh())->putJson($edit, $clear)->assertForbidden();
        $this->actingAs($visitor->fresh())->putJson($edit, $clear)->assertOk()
            ->assertJsonPath('recruitment_message', null)->assertJsonPath('recruitment_updated_at', null);
        $this->getJson($url)->assertOk()->assertJsonPath('can_join', true)->assertJsonPath('recruitment_message', null);
    }

    public function test_policy_is_visible_to_residents_and_only_the_current_mayor_can_change_it(): void
    {
        $this->prepareLand();
        $url = '/api/villages/'.self::CENTER_A;
        $outer = '/api/villages/'.self::RING_A[0];
        $edit = $url.'/policy';
        $message = str_repeat('🌱', 200);
        $input = ['message' => $message, 'previous_message' => null];
        $this->putJson($edit, $input)->assertUnauthorized();
        $mayor = User::create(['name' => '村長']);
        $version = $this->actingAs($mayor)->getJson($url.'/selection')->assertOk()->json('version');
        $this->postJson($url.'/found', compact('version'))->assertOk();
        $this->actingAs($mayor->fresh());
        $this->putJson($url.'/recruitment', ['message' => 'ようこそ', 'previous_message' => null])->assertOk();
        $this->putJson($outer.'/policy', $input)->assertForbidden();
        $this->putJson($edit, ['message' => $message.'あ'] + $input)->assertUnprocessable()->assertJsonValidationErrors('message');
        $this->putJson($edit, ['message' => "案内\u{202E}"] + $input)->assertUnprocessable()->assertJsonValidationErrors('message');
        $at = $this->freezeSecond()->toISOString();
        $this->putJson($edit, $input)->assertOk()->assertJsonPath('policy_message', $message)->assertJsonPath('policy_updated_at', $at);
        $this->travel(1)->second();
        $this->putJson($edit, $input)->assertOk()->assertJsonPath('policy_updated_at', $at);
        $this->putJson($edit, ['message' => '競合'] + $input)->assertConflict();

        // 参加前には中心・周辺・入村確認のどれからも方針を読めない。
        $visitor = User::create(['name' => '新しい人']);
        $this->actingAs($visitor);
        foreach ([$url, $outer, $outer.'/selection'] as $path) {
            $this->getJson($path)->assertOk()->assertJsonPath('recruitment_message', 'ようこそ')
                ->assertJsonMissingPath('policy_message')->assertJsonMissingPath('policy_updated_at');
        }
        $this->postJson($url.'/join')->assertOk();
        $this->actingAs($visitor->fresh());
        foreach ([$url, $outer] as $path) {
            $this->getJson($path)->assertOk()->assertJsonPath('policy_message', $message)->assertJsonPath('policy_updated_at', $at);
        }
        $clear = ['message' => '  ', 'previous_message' => $message];
        $this->putJson($edit, $clear)->assertForbidden();
        // 村長の交代後は後任だけが方針を引き継げる。募集文は消えない。
        $mayor->fresh()->village->update(['mayor_user_id' => $visitor->id]);
        $this->actingAs($mayor->fresh())->putJson($edit, $clear)->assertForbidden();
        $this->actingAs($visitor->fresh())->putJson($edit, $clear)->assertOk()
            ->assertJsonPath('policy_message', null)->assertJsonPath('policy_updated_at', null);
        $this->getJson($url)->assertOk()->assertJsonPath('recruitment_message', 'ようこそ');
    }

    public function test_only_current_residents_can_replace_or_remove_the_current_flag(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('村旗の画像テストはGDを利用する');
        }
        $disk = \Illuminate\Support\Facades\Storage::fake('public');
        $village = Village::findOrFail(8);
        $url = '/api/villages/'.$village->hex_id;
        $resident = User::create(['name' => '村民']);
        $resident->forceFill(['village_id' => 8, 'village_joined_at' => now()])->save();
        $outsider = User::create(['name' => '別村']);
        $outsider->forceFill(['village_id' => 9])->save();
        $flag = fn () => \Illuminate\Http\UploadedFile::fake()->image('flag.png', 256, 256);
        $headers = ['Accept' => 'application/json'];
        $this->deleteJson($url.'/flag', ['version' => null])->assertUnauthorized();
        $this->actingAs($outsider)->post($url.'/flag', ['version' => '', 'flag' => $flag()], $headers)->assertForbidden();
        $this->actingAs($resident)->post($url.'/flag', ['version' => '', 'flag' => \Illuminate\Http\UploadedFile::fake()->image('wrong.png', 128, 256)], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('flag');
        $created = $this->post($url.'/flag', ['version' => '', 'flag' => $flag()], $headers)->assertOk()->json();
        $this->actingAs($outsider)->getJson($url)->assertJsonPath('flag_url', $created['flag_url']);
        $this->deleteJson($url.'/flag', ['version' => $created['flag_version']])->assertForbidden();
        $this->actingAs($resident)->post($url.'/flag', ['version' => '', 'flag' => $flag()], $headers)->assertConflict();
        $updated = $this->post($url.'/flag', ['version' => $created['flag_version'], 'flag' => $flag()], $headers)->assertOk()->json();
        $this->assertNotSame($created['flag_version'], $updated['flag_version']);
        $disk->assertMissing('villages/8/'.$created['flag_version']);
        $disk->assertExists('villages/8/'.$updated['flag_version']);
        $this->deleteJson($url.'/flag', ['version' => $created['flag_version']])->assertConflict();
        // 設定を開いた後に移籍した場合も保存直前の所属で判定する。
        DB::table('users')->where('id', $resident->id)->update(['village_id' => 9]);
        $this->deleteJson($url.'/flag', ['version' => $updated['flag_version']])->assertForbidden();
        $this->assertSame($updated['flag_version'], $village->fresh()->flag_filename);
        $outsider->forceFill(['village_id' => 8])->save();
        $this->actingAs($outsider)->deleteJson($url.'/flag', ['version' => $updated['flag_version']])->assertOk()->assertJsonPath('flag_url', null);
        $this->assertSame([], $disk->allFiles('villages'));
    }

    public function test_simultaneous_village_names_notify_once_and_tell_both_residents_the_winning_name(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('同時命名の検証にはpcntlを使用します。');
        }
        $url = '/api/villages/882e60eaa3fffff';
        $residents = [];
        foreach (['先住', '後住'] as $name) {
            $user = User::create(['name' => $name]);
            $this->actingAs($user)->postJson($url.'/join')->assertOk();
            if (!$residents) {
                $this->putJson($url.'/name', ['decision' => 'skip'])->assertOk();
            }
            $residents[] = $user->id;
        }
        $file = null;
        if (DB::connection()->getDriverName() === 'sqlite') {
            $file = tempnam(sys_get_temp_dir(), 'hivee-naming-');
            DB::statement('VACUUM INTO ?', [$file]);
            config(['database.connections.sqlite.database' => $file, 'database.connections.sqlite.transaction_mode' => 'IMMEDIATE']);
        }
        DB::purge();
        $workers = [];
        try {
            foreach ($residents as $id) {
                [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
                $pid = pcntl_fork();
                if ($pid === 0) {
                    fclose($parent);
                    fread($child, 1);
                    try {
                        $response = $this->actingAs(User::findOrFail($id))->putJson($url.'/name', ['decision' => 'name', 'name' => '村'.$id]);
                        fwrite($child, json_encode([$response->status(), $response->json('message'),
                            $response->json('initial_data.user.village.display_name')], JSON_THROW_ON_ERROR));
                        exit(0);
                    } catch (\Throwable $e) {
                        fwrite(STDERR, $e->getMessage());
                        exit(1);
                    }
                }
                $this->assertGreaterThan(0, $pid);
                fclose($child);
                $workers[] = [$pid, $parent];
            }
            foreach ($workers as [, $pipe]) {
                fwrite($pipe, '1');
            }
            $results = [];
            foreach ($workers as [$pid, $pipe]) {
                $results[] = json_decode(stream_get_contents($pipe), true, flags: JSON_THROW_ON_ERROR);
                fclose($pipe);
                pcntl_waitpid($pid, $status);
                $this->assertSame(0, pcntl_wexitstatus($status));
            }
            $this->assertEqualsCanonicalizing([200, 409], array_column($results, 0));
            $winner = Village::findOrFail(9)->name;
            [, $message, $display] = collect($results)->first(fn ($r) => $r[0] === 409);
            $this->assertSame('村名はすでに「'.$winner.'」に決まりました。', $message);
            $this->assertSame($winner, $display);
            $this->assertDatabaseCount('notifications', 2);
            foreach ($residents as $id) {
                $this->assertDatabaseHas('notifications', ['user_id' => $id, 'notification_type' => \App\Models\Notification::TYPE_VILLAGE_NAME]);
            }
        } finally {
            DB::disconnect();
            if ($file !== null) {
                unlink($file);
            }
        }
    }

    public function test_transfers_require_confirmation_of_current_membership_and_respect_the_exact_deadline(): void
    {
        $this->connectTransferVillages();
        (require database_path('migrations/2026_12_05_070000_add_village_transfer_state_to_users.php'))->up();
        $home = '/api/villages/882e60eaa1fffff';
        $away = '/api/villages/882e60eaa3fffff';
        $this->getJson($away.'/transfer')->assertUnauthorized();
        $owner = User::create(['name' => '移籍者']);
        $this->actingAs($owner);
        $this->getJson($away.'/transfer')->assertConflict();
        $this->freezeSecond();
        $this->postJson($home.'/join')->assertOk();
        $this->getJson($home.'/transfer')->assertConflict();
        $this->assertNull($owner->fresh()->village_transfer_available_at);
        $this->travel(1)->second();
        // 既存村への移籍プレビューでも募集文とその更新時刻を返し、移籍そのものの条件には含めない。
        $at = now();
        Village::findOrFail(9)->update(['recruitment_message' => 'はじめての方も歓迎', 'recruitment_updated_at' => $at]);
        $quote = $this->getJson($away.'/transfer')->assertOk()->assertJsonPath('cooldown_hours', 3)
            ->assertJsonPath('recruitment_message', 'はじめての方も歓迎')->assertJsonPath('recruitment_updated_at', $at->toISOString())->json();
        $input = $quote + ['reference' => (string) \Illuminate\Support\Str::uuid()];
        DB::table('villages')->where('id', 9)->update(['is_developable' => false]);
        $this->postJson($away.'/transfer', $input)->assertUnprocessable();
        DB::table('villages')->where('id', 9)->update(['is_developable' => null]);
        $this->postJson($away.'/transfer', array_replace($input, ['cooldown_hours' => 0]))->assertConflict();
        $this->postJson($away.'/transfer', $input)->assertOk()->assertJsonPath('user.village_id', 9)
            ->assertJsonPath('user.village_naming_pending', true);
        $joined = $owner->fresh()->village_joined_at;
        $this->assertEquals(now(), $joined);
        $this->travel(1)->second();
        $this->postJson($away.'/transfer', $input)->assertOk();
        $this->assertEquals($joined, $owner->fresh()->village_joined_at);
        $this->getJson($home.'/transfer')->assertConflict()->assertJsonPath('message', '移動できません。あと3時間滞在する必要があります。');
        $back = ['reference' => (string) \Illuminate\Support\Str::uuid(), 'previous_transfer' => $input['reference'],
            'path' => array_reverse($quote['path']), 'seconds' => $quote['seconds'],
            'origin_id' => 9, 'cooldown_hours' => 3];
        $this->travelTo($joined->copy()->addHours(3)->subSecond());
        $this->postJson($home.'/transfer', $back)->assertConflict();
        $this->travel(1)->second();
        $this->postJson($home.'/transfer', $back)->assertOk()->assertJsonPath('user.village_id', 8);
        $this->putJson($away.'/name', ['decision' => 'name', 'name' => '移籍後'])->assertConflict();
        // 一周して同じ村に戻っても、古い確認画面は使えない。
        $this->postJson($away.'/transfer', $input)->assertConflict();
    }

    // テストの村は互いに孤立しているため、移籍テストでのみ往復経路を用意する。
    private function connectTransferVillages(string $from = '882e60eaa1fffff', string $to = '882e60eaa3fffff'): void
    {
        DB::table('village_neighbors')->insert([
            ['hex_id' => $from, 'neighbor_hex_id' => $to],
            ['hex_id' => $to, 'neighbor_hex_id' => $from],
        ]);
    }

    public function test_transfer_waits_for_everyone_and_moves_the_party_once_after_unloading(): void
    {
        $this->connectTransferVillages();
        DB::table('item_categories')->insert(['id' => 1, 'code' => 'equipment', 'name' => '装備品']);
        DB::table('items')->insert(['id' => 1, 'category_id' => 1, 'code' => 'ring', 'name' => '指輪', 'unit_weight' => 1]);
        (require database_path('migrations/2026_12_05_070000_add_village_transfer_state_to_users.php'))->up();
        $at = $this->freezeSecond();
        $owner = User::create(['name' => '移籍者']);
        $owner->forceFill(['village_id' => 8])->save();
        foreach ([1, 2] as $slot) {
            $id = DB::table('characters')->insertGetId(['user_id' => $owner->id, 'name' => '妖精'.$slot, 'specialty' => 2, 'slot' => $slot,
                'village_id' => 9, 'destination_village_id' => 8, 'arrives_at' => $at->copy()->addSeconds($slot - 1)]);
            DB::table('equipment_instances')->insert(['user_id' => $owner->id, 'carrier_id' => $id]);
        }
        config(['village.transfer_cooldown_hours' => 0]);
        $this->actingAs($owner);
        $url = '/api/villages/882e60eaa3fffff/transfer';
        $this->getJson($url)->assertConflict();
        $this->assertDatabaseHas('equipment_instances', ['id' => 1, 'carrier_id' => null]);
        $this->assertDatabaseHas('characters', ['slot' => 2, 'destination_village_id' => 8]);
        $this->travel(1)->second();
        $this->assertSame(1, \App\Services\CharacterArrivals::settle($owner->id));
        $this->assertDatabaseHas('characters', ['slot' => 2, 'village_id' => 8, 'destination_village_id' => null]);
        $this->assertDatabaseHas('equipment_instances', ['id' => 2, 'carrier_id' => null]);
        $quote = $this->getJson($url)->assertOk()->assertJsonPath('seconds', 10)->json()
            + ['reference' => (string) \Illuminate\Support\Str::uuid()];
        // 不成立・同じ移籍の再送は通知せず、移籍成立と全員の到着で各1回だけ同期する。
        Event::fake([ChatRoomsChanged::class]);
        $this->postJson($url, array_replace($quote, ['seconds' => 1]))->assertConflict();
        Event::assertNotDispatched(ChatRoomsChanged::class);
        $response = $this->postJson($url, $quote)->assertOk()->assertJsonPath('user.village_id', 9)
            ->assertJsonPath('user.village_journey.path', $quote['path'])->assertJsonPath('characters.0.destination_village_id', 9)
            ->assertJsonPath('characters.1.destination_village_id', 9);
        $this->assertNull($owner->fresh()->village_transfer_available_at);
        $this->travel(9)->seconds();
        $this->postJson($url, $quote)->assertOk()->assertJsonPath('user.village_journey', $response->json('user.village_journey'));
        Event::assertDispatchedTimes(ChatRoomsChanged::class, 1);
        $this->getJson('/api/villages/882e60eaa1fffff/transfer')->assertConflict();
        $this->travel(1)->second();
        $this->getJson('/api/initial-data')->assertOk()->assertJsonPath('user.village_journey', null)
            ->assertJsonPath('characters.0.village_id', 9)->assertJsonPath('characters.1.village_id', 9)
            ->assertJsonPath('characters.1.destination_village_id', null);
        Event::assertDispatchedTimes(ChatRoomsChanged::class, 2);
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

    // 入村テストと同じスキーマを利用し、本物の配信先には書き込まない。
    public function test_terrain_snapshot_is_split_deterministic_and_recoverable(): void
    {
        $publisher = TerrainPublisher::local();
        $directory = storage_path('framework/testing/terrain-'.getmypid().'/public/');
        DB::table('villages')->where('id', 8)->update(['prefecture_id' => 27]);
        DB::table('villages')->where('id', 9)->update(['center_village_id' => null]);
        $manifest = $publisher->publish();
        $this->assertSame(['global', 'unassigned', 'jp-27'], array_column($manifest['files'], 'region'));
        foreach ($manifest['files'] as $f) {
            $gzip = file_get_contents($directory.$f['file']);
            $raw = gzdecode($gzip);
            $this->assertSame($f['size'], strlen($gzip));
            $this->assertSame($f['raw_size'], strlen($raw));
            $this->assertSame($f['checksum'], 'sha256:'.hash('sha256', $raw));
            $rows = json_decode($raw, true);
            $this->assertCount($f['count'], $rows);
            if ($f['type'] === 'cells') {
                $this->assertSame(['hex_id', 'terrain_code'], array_keys($rows[0]));
            }
        }
        Village::findOrFail(8)->forceFill(['name' => '更新後の村'])->save();
        $this->assertFalse($publisher->needsPublish());
        $this->travel(1)->hour();
        $this->assertSame($manifest, $publisher->publish());

        // ロールバックした変更では発行しない。同じトランザクションの大量編集は1回だけ生成する。
        DB::beginTransaction();
        Village::findOrFail(8)->forceFill(['prefecture_id' => 28])->save();
        DB::rollBack();
        $this->assertFalse($publisher->needsPublish());
        DB::transaction(function () use ($publisher) {
            \App\Models\Terrain::findOrFail('plain')->forceFill(['color' => '#123456'])->save();
            Village::findOrFail(8)->forceFill(['prefecture_id' => 28])->save();
            $this->assertFalse($publisher->needsPublish());
        });
        $changed = $publisher->publish(true);
        $this->assertNotNull($changed);
        $this->assertNull($publisher->publish(true));
        $this->assertNotSame($manifest['version'], $changed['version']);
        $this->assertSame($manifest['files'][1], $changed['files'][1]);
        $this->assertFileExists($directory.$manifest['files'][2]['file']);

        // 生成失敗後も公開中のmanifestと旧版は読め、修正後の再試行で削除も反映される。
        DB::table('villages')->where('id', 9)->update(['hex_id' => 'broken']);
        try {
            $publisher->publish();
            $this->fail('不正なマスを含む版を公開しました');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('broken', $e->getMessage());
        }
        $this->assertTrue($publisher->needsPublish());
        $this->assertSame($changed, json_decode(file_get_contents($directory.'manifest.json'), true));
        Village::findOrFail(9)->delete();
        $this->assertCount(2, $publisher->publish(true)['files']);
    }

    public function test_dynamic_map_only_returns_exceptions_without_terrain_queries(): void
    {
        $this->createHarvestPreviewTables();
        $url = '/api/world/villages?layer=dynamic&south=34&north=35&west=135&east=136';
        DB::table('villages')->where('id', 8)->update(['level' => 3, 'flag_filename' => 'flag.png']);
        DB::table('villages')->where('id', 9)->update(['center_village_id' => null]);
        DB::enableQueryLog();
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'cells')
            ->assertJsonPath('cells.0.level', 3)->assertJsonPath('cells.0.name', '若葉村')
            ->assertJsonPath('cells.0.flag_url', asset('storage/villages/8/flag.png'))
            ->assertJsonMissingPath('cells.0.terrain_code')->assertJsonMissingPath('cells.0.terrain_color');
        $this->assertStringNotContainsString('terrains', implode(' ', array_column(DB::getQueryLog(), 'query')));
        DB::disableQueryLog();
        DB::table('villages')->where('id', 9)->update(['can_pass' => false, 'is_developable' => true, 'is_territory_eligible' => false]);
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'cells')->assertJsonFragment([
            'hex_id' => '882e60eaa3fffff', 'can_pass' => false, 'is_developable' => true, 'is_territory_eligible' => false,
        ]);
    }

    public function test_world_village_list_filters_by_latitude_and_longitude(): void
    {
        $this->createHarvestPreviewTables();
        $url = '/api/world/villages';
        DB::table('villages')->where('id', 8)->update(['level' => 3, 'flag_filename' => 'flag.png']);

        // 一覧はゲストにも返し、村の地形色と精霊樹に必要な項目を含める。
        $this->getJson($url.'?south=34.7&north=34.73&west=135.50&east=135.51')
            ->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.hex_id', '882e60eaa1fffff')
            ->assertJsonPath('0.terrain_color', '#aaccee')
            ->assertJsonPath('0.flag_url', asset('storage/villages/8/flag.png'))
            ->assertJsonPath('0.is_developable', true)
            ->assertJsonPath('0.level', 3);
        $this->getJson($url.'?south=34.72&north=34.73&west=135.50&east=135.53')
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.hex_id', '882e60eaa3fffff')
            ->assertJsonMissingPath('0.flag_url');
        $this->getJson($url.'?south=33&north=34&west=135&east=136')
            ->assertOk()->assertExactJson([]);
        $this->getJson($url)->assertUnprocessable()
            ->assertJsonValidationErrors(['south', 'north', 'west', 'east']);
        $this->getJson($url.'?south=36&north=34&west=135&east=181')->assertUnprocessable()
            ->assertJsonValidationErrors(['north', 'east']);
    }

    public function test_world_village_list_accepts_bounds_across_the_date_line(): void
    {
        $this->createHarvestPreviewTables();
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

    public function test_village_settings_store_only_developability_differences(): void
    {
        // 開村済みの区画は無人でも中心の許可を解除できないため、ここでは未開村のマスを使う。
        DB::table('villages')->where('id', 8)->update(['center_village_id' => null]);
        config(['settings.username' => 'test-admin', 'settings.password' => 'test-password']);
        $headers = ['Authorization' => 'Basic '.base64_encode('test-admin:test-password')];
        $hex = '882e60eaa1fffff';
        $url = "/settings/api/villages/{$hex}/developability";
        $this->patchJson($url, ['is_developable' => 0])->assertUnauthorized();
        $this->patchJson($url, [], $headers)->assertJsonValidationErrors('is_developable');
        $this->patchJson($url, ['is_developable' => 2], $headers)->assertJsonValidationErrors('is_developable');
        $this->patchJson('/settings/api/villages/unknown/developability', ['is_developable' => 1], $headers)->assertNotFound();

        // 既定値と同じ選択、および明示的な継承が、直前の上書きも解除することを確認する。
        foreach ([[0, 1, 1], [0, 0, null], [1, 0, 0], [1, 1, null], [1, 0, 0], [1, null, null]] as [$base, $choice, $raw]) {
            DB::table('terrains')->where('code', 'plain')->update(['is_developable' => $base]);
            $expected = [
                'hex_id' => $hex,
                'terrain_is_developable' => (bool) $base,
                'is_developable_override' => $raw === null ? null : (bool) $raw,
                'is_developable' => (bool) ($raw ?? $base),
            ];
            $this->patchJson($url, ['is_developable' => $choice], $headers)->assertOk()->assertJson($expected);
            $this->getJson('/settings/api/villages', $headers)->assertOk()->assertJsonFragment($expected);
            $this->assertDatabaseHas('villages', ['hex_id' => $hex, 'is_developable' => $raw, 'can_pass' => null]);
            $this->assertDatabaseHas('villages', ['id' => 9, 'is_developable' => null]);
            $this->assertDatabaseHas('terrains', ['code' => 'plain', 'is_developable' => $base]);
        }
    }

    public function test_village_settings_recheck_residents_at_save_and_allow_reopening(): void
    {
        // 領域の有無による保護とは別に、既存の村人を保存時に必ず確認する。
        DB::table('villages')->where('id', 8)->update(['center_village_id' => null]);
        config(['settings.username' => 'test-admin', 'settings.password' => 'test-password']);
        $headers = ['Authorization' => 'Basic '.base64_encode('test-admin:test-password')];
        $hex = '882e60eaa1fffff';
        $url = "/settings/api/villages/{$hex}/developability";
        $this->getJson('/settings/api/villages', $headers)->assertOk()
            ->assertJsonFragment(['hex_id' => $hex, 'disable_reason' => null]);

        // 一覧を開いた後に村人が増えた場合も、妖精が0体の時点で拒否する。
        $user = User::forceCreate(['name' => '村人', 'village_id' => 8]);
        $this->patchJson($url, ['is_developable' => 0], $headers)->assertStatus(409)
            ->assertJsonPath('message', $hex.'　村人がいるため、入村不可にできません。');
        $this->assertDatabaseHas('villages', ['id' => 8, 'is_developable' => null]);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'village_id' => 8]);

        // 旧データを入村可に修復したり、許可する地形に戻したりする操作は妨げない。
        DB::table('villages')->where('id', 8)->update(['is_developable' => false]);
        $this->patchJson($url, ['is_developable' => null], $headers)->assertOk()
            ->assertJsonPath('is_developable', true)->assertJsonPath('is_developable_override', null)
            ->assertJsonPath('disable_reason', '村人がいるため、入村不可にできません。');
    }

    public function test_village_settings_protect_a_visiting_fairy_when_reverting_to_blocked_terrain(): void
    {
        // 駐屯が解かれた後は設定できる未開村のマスで確認する。
        DB::table('villages')->where('id', 9)->update(['center_village_id' => null]);
        config(['settings.username' => 'test-admin', 'settings.password' => 'test-password']);
        $headers = ['Authorization' => 'Basic '.base64_encode('test-admin:test-password')];
        $hex = '882e60eaa3fffff';
        $url = "/settings/api/villages/{$hex}/developability";
        DB::table('terrains')->insert(['code' => 'sea', 'name' => '海', 'is_developable' => false]);
        DB::table('villages')->where('id', 9)->update(['terrain_code' => 'sea', 'is_developable' => true]);
        $user = User::forceCreate(['name' => '旅人', 'village_id' => 8]);
        $fairy = Character::forceCreate(['user_id' => $user->id, 'village_id' => 9, 'name' => '花',
            'slot' => 1, 'specialty' => 1, 'stationed_at' => now()]);
        $this->getJson('/settings/api/villages', $headers)->assertOk()
            ->assertJsonFragment(['hex_id' => $hex, 'disable_reason' => '駐屯中の妖精がいるため、入村不可にできません。']);

        // 地形継承と地形と同じ0の指定は、どちらも実効値が不可になる。
        foreach ([null, 0] as $choice) {
            $this->patchJson($url, ['is_developable' => $choice], $headers)->assertStatus(409);
        }
        $this->assertDatabaseHas('villages', ['id' => 9, 'is_developable' => 1]);
        $this->assertDatabaseHas('characters', ['id' => $fairy->id, 'village_id' => 9]);

        // 村詳細と同じく、移動中は出発元に駐屯中とは数えない。
        $fairy->forceFill(['destination_village_id' => 8, 'stationed_at' => null])->save();
        $this->patchJson($url, ['is_developable' => null], $headers)->assertOk()
            ->assertJsonPath('is_developable', false)->assertJsonPath('disable_reason', null);
    }

    public function test_bulk_terrain_change_cannot_disable_occupied_villages_or_partially_save(): void
    {
        // 9は中心拠点としての保護を受けない地形継承マス。
        DB::table('villages')->where('id', 9)->update(['center_village_id' => null]);
        config(['settings.username' => 'test-admin', 'settings.password' => 'test-password']);
        $headers = ['Authorization' => 'Basic '.base64_encode('test-admin:test-password')];
        DB::table('prefectures')->insert(['id' => 27, 'name' => '大阪府']);
        DB::table('terrains')->insert(['code' => 'sea', 'name' => '海', 'is_developable' => null]);
        User::forceCreate(['name' => '村人', 'village_id' => 8]);
        $occupied = '882e60eaa1fffff';
        $new = '882e60eaa5fffff';
        $payload = [
            'mode' => 'save', 'prefecture_id' => 27, 'terrain_code' => 'sea',
            'villages' => [
                ['hex_id' => $new, 'latitude' => 34.7, 'longitude' => 135.5],
                ['hex_id' => '882e60eaa3fffff', 'latitude' => 34.72, 'longitude' => 135.52],
                ['hex_id' => $occupied, 'latitude' => 34.71, 'longitude' => 135.51],
            ],
            'neighbors' => [[$new, $occupied]],
        ];
        $this->postJson('/settings/api/villages', $payload, $headers)->assertStatus(409);
        $this->assertDatabaseMissing('villages', ['hex_id' => $new]);
        $this->assertDatabaseHas('villages', ['id' => 8, 'terrain_code' => 'plain']);
        $this->assertDatabaseHas('villages', ['id' => 9, 'terrain_code' => 'plain']);
        $this->assertDatabaseCount('village_neighbors', 0);

        // 地形を変更しても村の上書きで入村可が維持される場合は保存できる。
        DB::table('villages')->where('id', 8)->update(['is_developable' => true]);
        $this->postJson('/settings/api/villages', $payload, $headers)->assertOk();
        $this->assertDatabaseHas('villages', ['id' => 8, 'terrain_code' => 'sea', 'is_developable' => 1]);
        $this->assertDatabaseHas('villages', ['hex_id' => $new]);
        $this->assertDatabaseCount('village_neighbors', 2);
    }

    public function test_surrounding_flag_is_independent_of_center_and_passability(): void
    {
        config(['settings.username' => 'test-admin', 'settings.password' => 'test-password']);
        $this->withBasicAuth('test-admin', 'test-password');
        $hex = '882e60eaa3fffff';
        $url = "/settings/api/villages/{$hex}/developability";
        DB::table('terrains')->insert(['code' => 'river', 'name' => '川', 'is_developable' => false, 'is_territory_eligible' => true]);
        DB::table('villages')->where('id', 9)->update(['terrain_code' => 'river', 'center_village_id' => null]);

        // 川を中心にできないことと、周囲の土地として扱うことは両立する。
        $this->getJson('/settings/api/villages')->assertOk()->assertJsonFragment([
            'hex_id' => $hex, 'is_developable' => false, 'is_territory_eligible' => true, 'territory_role' => null,
        ]);
        $this->patchJson($url, ['is_territory_eligible' => 2])->assertJsonValidationErrors('is_territory_eligible');
        $this->patchJson($url, ['is_territory_eligible' => null, 'is_developable' => 1])->assertUnprocessable();
        $this->patchJson($url, ['is_territory_eligible' => 0])->assertOk()
            ->assertJsonPath('is_territory_eligible_override', false)->assertJsonPath('terrain_is_territory_eligible', true);
        $this->assertDatabaseHas('villages', ['id' => 9, 'is_developable' => null, 'can_pass' => null, 'is_territory_eligible' => 0]);

        // 上書きは地形の変更後も残し、明示的な継承または既定値と同じ指定でだけ解除する。
        $master = '/settings/api/terrains/river/territory';
        $this->patchJson($master, ['expected_is_territory_eligible' => true, 'is_territory_eligible' => false])->assertOk();
        $this->patchJson($master, ['expected_is_territory_eligible' => true, 'is_territory_eligible' => false])->assertStatus(409);
        $this->assertDatabaseHas('villages', ['id' => 9, 'is_territory_eligible' => 0]);
        foreach ([null, 0] as $reset) {
            $this->patchJson($url, ['is_territory_eligible' => 1])->assertOk()->assertJsonPath('is_territory_eligible', true);
            $this->patchJson($url, ['is_territory_eligible' => $reset])->assertOk()
                ->assertJsonPath('is_territory_eligible_override', null)->assertJsonPath('is_territory_eligible', false);
        }
    }

    public function test_territory_settings_cannot_split_an_existing_village_even_when_empty(): void
    {
        config(['settings.username' => 'test-admin', 'settings.password' => 'test-password']);
        $master = '/settings/api/terrains/plain/territory';
        $change = ['is_territory_eligible' => false, 'expected_is_territory_eligible' => true];
        $this->patchJson($master, $change)->assertUnauthorized();
        $this->withBasicAuth('test-admin', 'test-password');
        $this->patchJson($master, ['is_territory_eligible' => true])->assertUnprocessable();
        DB::table('prefectures')->insert(['id' => 27, 'name' => '大阪府']);
        DB::table('terrains')->where('code', 'plain')->update(['is_territory_eligible' => true]);
        DB::table('terrains')->insert(['code' => 'shrine', 'name' => '神社', 'is_developable' => false, 'is_territory_eligible' => false]);
        DB::table('villages')->whereIn('id', [8, 9])->update(['center_village_id' => 8]);

        // 中心だけでなく、周囲の土地が地形継承中のときのマスタ変更・一括変更・削除も保護する。
        $url = '/settings/api/villages';
        $this->patchJson("{$url}/882e60eaa1fffff/developability", ['is_developable' => false])->assertStatus(409);
        $satellite = "{$url}/882e60eaa3fffff/developability";
        $this->patchJson($satellite, ['is_territory_eligible' => false])->assertStatus(409);
        $this->patchJson($master, $change)->assertStatus(409);
        $payload = ['prefecture_id' => 27, 'terrain_code' => 'shrine',
            'villages' => [['hex_id' => '882e60eaa3fffff', 'latitude' => 34.72, 'longitude' => 135.52]]];
        foreach (['save', 'delete'] as $mode) {
            $this->postJson($url, ['mode' => $mode] + $payload)->assertStatus(409);
        }
        $this->assertDatabaseHas('villages', ['id' => 9, 'center_village_id' => 8, 'terrain_code' => 'plain']);
        // 「周囲可」を個別に指定した村があっても、地形の継承に戻して不可にはできない。
        DB::table('villages')->where('id', 9)->update(['is_territory_eligible' => true]);
        $this->patchJson($master, $change)->assertOk();
        $this->patchJson($satellite, ['is_territory_eligible' => null])->assertStatus(409);
        $this->assertDatabaseHas('villages', ['id' => 9, 'is_territory_eligible' => 1]);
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

    public function test_profile_edits_share_name_rules_and_fairy_names_are_saved_only_for_the_owner(): void
    {
        $owner = User::create(['name' => '村人']);
        $other = User::create(['name' => '隣人']);
        $this->actingAs($owner)->putJson('/api/world/settings/profile', ['name' => '新しい名', 'text_id' => $other->text_id])
            ->assertUnprocessable()->assertJsonValidationErrors('text_id');
        $this->putJson('/api/world/settings/profile', ['name' => '新しい名', 'text_id' => 'New_Id'])
            ->assertOk()->assertJsonPath('user.text_id', 'new_id');
        $this->putJson('/api/world/settings/profile', ['name' => '別名', 'text_id' => 'new_id'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->travel(30)->days();
        $owner->refresh()->forceFill(['name' => '【GM】既存名'])->save();
        $this->putJson('/api/world/settings/profile', ['text_id' => 'another_id'])->assertOk()->assertJsonPath('user.name', '【GM】既存名');
        $this->postJson('/api/villages/882e60eaa1fffff/join')->assertOk();
        $fairy = $this->postJson('/api/characters', ['name' => '小春', 'specialty' => 1])->assertOk()->json('characters.0.id');
        $this->actingAs($other)->postJson('/api/villages/882e60eaa1fffff/join')->assertOk();
        $foreign = $this->postJson('/api/characters', ['name' => '若葉', 'specialty' => 2])->assertOk()->json('characters.0.id');
        $change = ['id' => $fairy, 'name' => '風花'];
        $this->actingAs($owner)->putJson('/api/world/settings/fairies', ['fairies' => [$change, ['id' => $foreign, 'name' => '青葉']]])
            ->assertUnprocessable();
        $this->assertDatabaseHas('characters', ['id' => $fairy, 'name' => '小春']);
        $this->putJson('/api/world/settings/fairies', ['fairies' => [['id' => $fairy, 'name' => '123']]])->assertUnprocessable();
        $this->putJson('/api/world/settings/fairies', ['fairies' => [$change]])->assertOk()->assertJsonPath('characters.0.name', '風花');
    }

    public function test_public_bio_can_be_saved_and_cleared_independently_of_name_and_id_cooldowns(): void
    {
        $owner = User::create(['name' => '村人']);
        $other = User::create(['name' => '別の村人']);
        $url = '/api/world/settings/profile';
        // 絵文字と改行も各1文字。公開IDや名前が変更できない日でも自己紹介は更新できる。
        $bio = str_repeat('あ', 148)."\n🌱";
        $this->actingAs($owner)->putJson($url, ['name' => '花子', 'text_id' => 'hana'])->assertOk();
        $this->putJson($url, ['bio' => $bio, 'user_id' => $other->id])->assertOk()->assertJsonPath('user.bio', $bio);
        $this->assertNull($other->fresh()->bio);
        $this->getJson('/api/initial-data')->assertOk()->assertJsonPath('user.bio', $bio);
        $this->putJson($url, ['bio' => $bio.'あ'])->assertUnprocessable()->assertJsonValidationErrors('bio');
        $this->putJson($url, ['name' => '小春', 'bio' => '変更'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->putJson($url, ['text_id' => 'hana'])->assertOk()->assertJsonPath('user.bio', $bio);
        $this->putJson($url, ['bio' => ''])->assertOk()->assertJsonPath('user.bio', null);
        $this->assertNull($owner->fresh()->bio);
    }

    public function test_profile_change_periods_are_independent_and_expire_at_the_exact_second(): void
    {
        $this->travelTo(now()->startOfSecond());
        $first = now();
        $owner = User::create(['name' => '村人']);
        $url = '/api/world/settings/profile';
        $this->actingAs($owner)->putJson($url, ['name' => '花子'])->assertOk()->assertJsonPath('user.text_id_change_available_at', null);
        $this->travelTo($first->copy()->addDay());
        $this->putJson($url, ['text_id' => 'test_id'])->assertOk();
        $this->putJson($url, ['name' => '花子', 'text_id' => 'TEST_ID'])->assertOk();
        $this->travelTo($first->copy()->addDays(14)->subSecond());
        $this->putJson($url, ['name' => '風花', 'text_id' => 'next_id'])->assertUnprocessable()->assertJsonValidationErrors(['name', 'text_id']);
        $this->travel(1)->seconds();
        $this->putJson($url, ['name' => '風花', 'text_id' => 'next_id'])->assertUnprocessable()->assertJsonValidationErrors('text_id');
        $this->assertSame('花子', $owner->fresh()->name);
        $this->putJson($url, ['name' => '風花'])->assertOk();
        $this->travelTo($first->copy()->addDays(31)->subSecond());
        $this->putJson($url, ['text_id' => 'next_id'])->assertUnprocessable()->assertJsonValidationErrors('text_id');
        $this->travel(1)->seconds();
        $this->putJson($url, ['text_id' => 'next_id'])->assertOk();
    }

    public function test_fairy_avatar_requires_ownership_and_a_valid_image(): void
    {
        // 他人の妖精に対しては、アップロードの有無にかかわらず画像を変更できない。
        $disk = Storage::fake('public');
        $owner = User::create(['name' => '村人']);
        $id = DB::table('characters')->insertGetId([
            'user_id' => $owner->id, 'village_id' => 8, 'slot' => 1, 'name' => '小春', 'specialty' => 1, 'avatar' => 'before.png',
        ]);
        $file = "users/{$owner->id}/characters/$id/before.png";
        $disk->put($file, 'before');
        $url = "/api/world/settings/fairies/$id/avatar";
        $this->postJson($url)->assertUnauthorized();
        $this->deleteJson($url)->assertUnauthorized();
        $this->actingAs(User::create(['name' => '隣人']))->postJson($url)->assertNotFound();
        $this->deleteJson($url)->assertNotFound();
        $this->actingAs($owner)->postJson($url)->assertUnprocessable()->assertJsonValidationErrors('avatar');
        $this->post($url, ['avatar' => UploadedFile::fake()->createWithContent('wrong.png', 'no image')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('avatar');
        $this->assertDatabaseHas('characters', ['id' => $id, 'avatar' => 'before.png']);
        $disk->assertExists($file);
    }

    public function test_fairy_avatar_is_reencoded_replaced_and_reset_independently(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('妖精の画像保存はGDを有効にしたアプリ用PHP環境で検証する');
        }
        $disk = Storage::fake('public');
        $owner = User::create(['name' => '村人']);
        $this->actingAs($owner)->postJson('/api/villages/882e60eaa1fffff/join')->assertOk();
        $id = $this->postJson('/api/characters', ['name' => '小春', 'specialty' => 1])->assertOk()
            ->assertJsonPath('characters.0.avatar_url', null)->json('characters.0.id');
        $other = DB::table('characters')->insertGetId([
            'user_id' => $owner->id, 'village_id' => 8, 'slot' => 2, 'name' => '若葉', 'specialty' => 2, 'avatar' => 'other.png',
        ]);
        $root = "users/{$owner->id}/";
        $owner->forceFill(['avatar' => 'owner.png'])->save();
        $disk->put($root.'owner.png', 'owner');
        $disk->put($root."characters/$other/other.png", 'other');
        $url = "/api/world/settings/fairies/$id/avatar";
        $upload = fn ($file) => $this->post($url, ['avatar' => $file], ['Accept' => 'application/json']);

        // 元データ末尾の余分な情報を除去して再エンコードし、再読込時も同じURLを返す。
        $png = UploadedFile::fake()->image('face.png', 256, 256)->get();
        $response = $upload(UploadedFile::fake()->createWithContent('face.png', $png.'trailing-data'))->assertOk();
        $prefix = $root."characters/$id/";
        $first = $prefix.Character::findOrFail($id)->avatar;
        $response->assertJsonPath('characters.0.avatar_url', asset('storage/'.$first))->assertJsonMissingPath('characters.0.avatar');
        $this->getJson('/api/initial-data')->assertOk()->assertJsonPath('characters.0.avatar_url', asset('storage/'.$first));
        $this->assertStringNotContainsString('trailing-data', $disk->get($first));
        $this->assertSame([256, 256, IMAGETYPE_PNG], array_slice(getimagesizefromstring($disk->get($first)), 0, 3));

        // 画像の破損・規格違いで現在の画像が消えないことも確認する。
        foreach ([
            UploadedFile::fake()->image('small.png', 128, 128),
            UploadedFile::fake()->image('wrong.jpg', 256, 256),
            UploadedFile::fake()->image('large.png', 256, 256)->size(1025),
            UploadedFile::fake()->createWithContent('broken.png', substr($png, 0, 33)),
        ] as $invalid) {
            $upload($invalid)->assertUnprocessable()->assertJsonValidationErrors('avatar');
        }
        $disk->assertExists($first);
        $upload(UploadedFile::fake()->image('next.png', 256, 256))->assertOk();
        $second = $prefix.Character::findOrFail($id)->avatar;
        $this->assertNotSame($first, $second);
        $disk->assertMissing($first);
        $disk->assertExists($second);
        $this->deleteJson($url)->assertOk()->assertJsonPath('characters.0.avatar_url', null)
            ->assertJsonPath('characters.1.avatar_url', asset('storage/'.$root."characters/$other/other.png"))
            ->assertJsonPath('user.avatar_url', asset('storage/'.$root.'owner.png'));
        $this->deleteJson($url)->assertOk();
        $disk->assertMissing($second);
        $disk->assertExists([$root.'owner.png', $root."characters/$other/other.png"]);
    }

    public function test_registered_avatar_can_be_replaced_and_deleted(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('画像の保存・削除はGDを有効にしたアプリ用PHP環境で検証する');
        }
        $disk = \Illuminate\Support\Facades\Storage::fake('public');
        $owner = User::create(['name' => '村人']);
        $owner->forceFill(['avatar' => 'original.png'])->save();
        $prefix = "users/{$owner->id}/";
        $disk->put($prefix.'original.png', 'SNS');
        $url = '/api/world/settings/profile/avatar';
        $this->actingAs($owner)->post($url, ['avatar' => \Illuminate\Http\UploadedFile::fake()->image('wrong.png', 40, 100)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('avatar');
        $disk->assertExists($prefix.'original.png');
        $this->post($url, ['avatar' => \Illuminate\Http\UploadedFile::fake()->image('crop.png', 256, 256)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('user.has_custom_avatar', true);
        $file = $prefix.$owner->fresh()->avatar;
        $disk->assertExists($file);
        $disk->assertMissing($prefix.'original.png');
        $this->assertSame([256, 256], array_slice(getimagesizefromstring($disk->get($file)), 0, 2));
        $this->deleteJson($url)->assertOk()->assertJsonPath('user.has_custom_avatar', false)
            ->assertJsonPath('user.avatar_url', asset('/assets/images/icon-gender.svg'));
        $disk->assertMissing($file);
        $this->deleteJson($url)->assertOk();
    }

    public function test_withdrawal_and_legacy_soft_delete_allow_fresh_social_registration(): void
    {
        (require database_path('migrations/2026_10_13_231000_create_user_social_accounts_table.php'))->up();
        (require database_path('migrations/2026_09_02_145325_create_personal_access_tokens_table.php'))->up();
        $accounts = app(\App\Services\AccountIdentity::class);
        $owner = $accounts->social('google', 'one', 'existing@example.test');
        $owner->forceFill(['name' => '旧会員', 'text_id' => 'old_owner', 'village_id' => 8])->save();
        DB::table('characters')->insert(['user_id' => $owner->id, 'slot' => 1, 'name' => '花', 'specialty' => 1, 'village_id' => 8]);
        $this->assertSame($owner->id, $accounts->social('line', 'two', ' EXISTING@example.test ')->id);
        $this->actingAs($owner)->post('/account/withdraw', ['account' => $owner->id])->assertSessionHasErrors('confirm');
        $this->post('/account/withdraw', ['account' => $owner->id, 'confirm' => '1'])->assertRedirect('/');
        $this->assertGuest();
        $this->assertSoftDeleted('users', ['id' => $owner->id]);
        $this->assertDatabaseCount('user_social_accounts', 0);
        $new = $accounts->social('line', 'two', 'existing@example.test');
        $this->assertNotEquals($owner->id, $new->id);
        $this->assertTrue($new->requiresProfileSetup());
        $this->assertNull($new->village_id);
        $this->assertSame(0, $new->characters()->count());
        $new->delete(); // 旧管理画面の論理削除はSNS連携を残す
        $again = $accounts->social('line', 'two', 'existing@example.test');
        $this->assertNotEquals($new->id, $again->id);
        $this->assertSame(1, User::count());
        $this->assertDatabaseCount('user_social_accounts', 1);
    }

    public function test_unverified_social_email_needs_a_single_use_proof_to_link(): void
    {
        (require database_path('migrations/2026_10_13_231000_create_user_social_accounts_table.php'))->up();
        $owner = User::create(['name' => '村人', 'email' => 'member@example.test']);
        $provider = \Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->andReturn((new SocialUser)->map(['id' => 'new-line', 'email' => $owner->email]));
        Socialite::shouldReceive('driver')->with('line')->andReturn($provider);
        $code = null;
        Mail::shouldReceive('send')->once()->andReturnUsing(function ($view, $data) use (&$code) {
            $code = $data['code'];
        });
        $this->get('/login/line/callback')->assertRedirect('/login/verify-email');
        $this->assertGuest();
        $this->assertDatabaseCount('user_social_accounts', 0);
        $this->post('/login/verify-email', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post('/login/verify-email', ['code' => $code])->assertRedirect('/world');
        $this->assertAuthenticatedAs($owner);
        $this->post('/login/verify-email', ['code' => $code])->assertRedirect('/');
        $this->assertDatabaseCount('user_social_accounts', 1);
    }

    public function test_menu_bag_full_tracks_each_fairy_and_clears_after_unloading(): void
    {
        $owner = User::create(['name' => '村人']);
        $owner->forceFill(['village_id' => 8])->save();
        $this->actingAs($owner);
        DB::table('item_categories')->insert(['id' => 1, 'code' => 'material', 'name' => '素材']);
        DB::table('items')->insert(['id' => 1, 'category_id' => 1, 'code' => 'herb', 'name' => '薬草', 'unit_weight' => 10]);
        // 通常品90と運搬装備10で上限ちょうど。別の妖精の荷物とは合算しない。
        foreach ([1, 2] as $slot) {
            $id = DB::table('characters')->insertGetId(['user_id' => $owner->id, 'name' => '妖精'.$slot,
                'specialty' => 2, 'slot' => $slot, 'village_id' => 9]);
            DB::table('character_items')->insert(['character_id' => $id, 'item_id' => 1, 'quantity' => 9]);
            if ($slot === 1) {
                DB::table('equipment_instances')->insert(['user_id' => $owner->id, 'carrier_id' => $id]);
            }
        }
        $this->getJson('/api/initial-data')->assertOk()->assertJsonPath('characters.0.bag_full', true)
            ->assertJsonPath('characters.0.bag_weight', 100)->assertJsonPath('characters.0.bag_capacity', 100)
            ->assertJsonPath('characters.1.bag_weight', 90)->assertJsonPath('characters.1.bag_capacity', 100)
            ->assertJsonPath('characters.1.bag_full', false)->assertJsonMissingPath('characters.0.equipped_items');
        DB::table('character_items')->update(['quantity' => 11]);
        $this->getJson('/api/initial-data')->assertOk()->assertJsonPath('characters.1.bag_full', true);
        DB::table('character_items')->delete();
        DB::table('equipment_instances')->update(['carrier_id' => null]);
        DB::table('characters')->where('slot', 1)->update(['level' => 10]);
        $this->getJson('/api/initial-data')->assertOk()->assertJsonPath('characters.0.bag_full', false)
            ->assertJsonPath('characters.0.bag_weight', 0)->assertJsonPath('characters.0.bag_capacity', 127)
            ->assertJsonMissingPath('characters.0.equipped_items');
    }

    public function test_character_can_progress_past_level_30_to_50_without_losing_experience(): void
    {
        Event::fake([ExperienceUpdated::class]);
        $this->actingAs(User::create(['name' => 'test']));
        $this->postJson('/api/villages/882e60eaa1fffff/join')->assertOk();
        $this->postJson('/api/characters', ['name' => 'こはる', 'specialty' => 1])->assertOk();
        $fairy = Character::firstOrFail();
        $service = app(ExperienceService::class);

        // Lv30→31の7,100EXPの中間点と、上限直前のゲージ切り捨てを確認する。
        foreach ([
            [81_200, 30, 0],
            [84_750, 30, 50],
            [88_300, 31, 0],
            [308_699, 49, 99.99],
            [308_700, 50, 100],
            [309_000, 50, 100],
        ] as [$exp, $level, $percent]) {
            $service->award($fairy, $exp - $fairy->exp);
            $this->assertSame($exp, $fairy->refresh()->exp);
            $this->getJson('/api/initial-data')->assertOk()
                ->assertJsonPath('characters.0.level', $level)
                ->assertJsonPath('characters.0.exp_progress_percent', $percent)
                ->assertJsonPath('characters.0.bag_capacity', 100 + 3 * ($level - 1));
        }
    }

    public function test_initial_data_reflects_committed_experience_for_each_curve(): void
    {
        // 精霊樹の履歴もEXPと同じ確定・取消の単位になることを確認する。
        (require database_path('migrations/2026_12_19_010000_create_spirit_tree_events.php'))->up();
        Event::fake([ExperienceUpdated::class]);
        $this->actingAs(User::create(['name' => 'test']));
        $this->postJson('/api/villages/882e60eaa1fffff/join')->assertOk();
        $this->postJson('/api/characters', ['name' => 'こはる', 'specialty' => 1])
            ->assertOk();
        $character = Character::firstOrFail();
        $service = app(ExperienceService::class);
        // 妖精のLv2→3は250EXP。精霊樹のLv1→2とそれぞれ半分の位置にする。
        $service->award($character, 275);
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
        $service->award($character, 125);
        $this->getJson('/api/initial-data')->assertJsonPath('characters.0.level', 3)
            ->assertJsonPath('characters.0.exp_progress_percent', 0);
        $service->award($character, 1000000);
        $this->getJson('/api/initial-data')->assertJsonPath('characters.0.level', 50)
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
        $this->assertDatabaseCount('spirit_tree_events', 0);
        $this->assertDatabaseMissing('notifications', ['notification_type' => \App\Models\Notification::TYPE_VILLAGE_LEVEL]);
        $service->award($village, 350);
        $this->assertDatabaseHas('spirit_tree_events', ['kind' => 'level_up', 'village_id' => 8, 'after_level' => 2]);
        $this->assertDatabaseHas('notifications', ['notification_type' => \App\Models\Notification::TYPE_VILLAGE_LEVEL,
            'related_id' => $village->id, 'user_id' => $character->user_id]);
        $this->getJson('/api/initial-data')->assertJsonPath('user.village.exp_progress_percent', 16.66);
        $service->award($village, 15_786_100);
        $this->getJson('/api/initial-data')->assertJsonPath('user.village.level', 100)
            ->assertJsonPath('user.village.exp_progress_percent', 100);
    }

    public function test_travel_rechecks_routes_and_ownership_and_finishes_once_at_the_deadline(): void
    {
        $this->freezeSecond();
        $url = '/api/villages/882e60eaa3fffff/travel';
        $this->getJson($url)->assertUnauthorized();
        $owner = User::create(['name' => '旅人']);
        $this->actingAs($owner);
        $this->postJson('/api/villages/882e60eaa1fffff/join')->assertOk();
        $character = $this->postJson('/api/characters', ['name' => '小春', 'specialty' => 1])
            ->assertOk()->json('characters.0.id');
        $start = $url.'/'.$character;
        $quote = ['origin_id' => 8, 'seconds' => 13];
        DB::table('village_neighbors')->insert(['hex_id' => '882e60eaa1fffff', 'neighbor_hex_id' => '882e60eaa3fffff']);
        DB::table('terrains')->where('code', 'plain')->update(['movement_cost' => 1.25]);
        $this->getJson($url)->assertOk()->assertJsonPath('characters.0.steps', 1)->assertJsonPath('characters.0.seconds', 13);
        DB::table('villages')->where('id', 9)->update(['can_pass' => false]);
        $this->postJson($start, $quote)->assertUnprocessable();
        DB::table('terrains')->where('code', 'plain')->update(['can_pass' => false]);
        DB::table('villages')->update(['can_pass' => true]);
        $this->postJson($start, ['origin_id' => 8, 'seconds' => 1])->assertConflict();
        $this->postJson($start, $quote + ['return_home' => true])->assertConflict();
        $this->actingAs(User::create(['name' => '別人']))->postJson($start, $quote)->assertNotFound();
        // 出発直後に他端末へ駐屯解除を知らせ、再送や到着前の確認では再度配信しない。
        Event::fake([ChatRoomsChanged::class]);
        $this->actingAs($owner)->postJson($start, $quote)->assertOk()
            ->assertJsonPath('characters.0.village_id', 8)->assertJsonPath('characters.0.destination_village.id', 9)
            ->assertJsonPath('characters.0.destination_village.hex_id', '882e60eaa3fffff')
            ->assertJsonPath('characters.0.travel_path', ['882e60eaa1fffff', '882e60eaa3fffff'])
            ->assertJsonPath('characters.0.destination_village.display_name', '平地');
        $this->postJson($start, $quote)->assertConflict()->assertJsonPath('message', 'このキャラクターは移動中です。');
        $this->travel(12)->seconds();
        $this->assertSame(0, \App\Services\CharacterArrivals::settle());
        Event::assertDispatchedTimes(ChatRoomsChanged::class, 1);
        $this->travel(1)->second();
        $this->assertSame(1, \App\Services\CharacterArrivals::settle());
        $this->assertSame(0, \App\Services\CharacterArrivals::settle());
        Event::assertDispatchedTimes(ChatRoomsChanged::class, 2);
        $this->getJson('/api/initial-data')->assertOk()->assertJsonPath('characters.0.stay_village.id', 9)
            ->assertJsonPath('characters.0.destination_village_id', null)->assertJsonPath('characters.0.arrives_at', null)
            ->assertJsonPath('characters.0.destination_village', null)
            ->assertJsonPath('characters.0.travel_path', null)
            ->assertJsonPath('characters.0.departed_at', null);
        $this->postJson($start, $quote)->assertConflict();
        DB::table('village_neighbors')->insert(['hex_id' => '882e60eaa3fffff', 'neighbor_hex_id' => '882e60eaa1fffff']);
        $returnUrl = '/api/villages/882e60eaa1fffff/travel';
        $home = $this->getJson($returnUrl)->assertOk()->json('characters.0');
        $this->postJson($returnUrl.'/'.$character, [
            'return_home' => true, 'origin_id' => 9, 'seconds' => $home['seconds'], 'path' => $home['path'],
        ])->assertOk()->assertJsonPath('characters.0.destination_village.id', 8);
    }

    public function test_stationing_checks_developability_even_after_a_preview_or_departure(): void
    {
        $owner = User::create(['name' => '旅人']);
        $this->actingAs($owner);
        $from = '882e60eaa1fffff';
        $to = '882e60eaa3fffff';
        $this->postJson("/api/villages/{$from}/join")->assertOk();
        $id = $this->postJson('/api/characters', ['name' => '小春', 'specialty' => 1])->assertOk()->json('characters.0.id');
        DB::table('village_neighbors')->insert(['hex_id' => $from, 'neighbor_hex_id' => $to]);
        $url = "/api/villages/{$to}/travel";
        $quote = ['origin_id' => 8, 'seconds' => 10];
        $this->getJson($url)->assertOk();
        $dest = DB::table('villages')->where('id', 9);
        $dest->update(['is_developable' => false]);
        $this->getJson($url)->assertUnprocessable();
        $this->postJson($url.'/'.$id, $quote)->assertUnprocessable()
            ->assertJsonPath('message', 'このマスには駐屯できません。');
        $this->assertDatabaseHas('characters', ['id' => $id, 'village_id' => 8, 'destination_village_id' => null]);

        DB::table('terrains')->insert(['code' => 'sea', 'name' => '海', 'can_pass' => true, 'is_developable' => false]);
        $dest->update(['terrain_code' => 'sea', 'is_developable' => null]);
        $this->getJson($url)->assertUnprocessable();
        $dest->update(['is_developable' => true]);
        $this->getJson($url)->assertOk();
        $this->postJson($url.'/'.$id, $quote)->assertOk();
        $dest->update(['is_developable' => null]);
        $this->travel(11)->seconds();
        $this->assertSame(1, \App\Services\CharacterArrivals::settle());
        $this->assertDatabaseHas('characters', ['id' => $id, 'village_id' => 8, 'destination_village_id' => null, 'arrives_at' => null]);
    }

    public function test_fairy_can_station_on_unclaimed_and_outer_cells_without_changing_membership(): void
    {
        $this->freezeSecond();
        $this->prepareLand();
        $owner = User::create(['name' => '旅人']);
        $this->actingAs($owner)->postJson('/api/villages/882e60eaa1fffff/join')->assertOk();
        $id = $this->postJson('/api/characters', ['name' => '小春', 'specialty' => 1])->assertOk()->json('characters.0.id');
        // DB上でつないでもH3上の173マスは縮まらない。遠方への強制出発も拒否する。
        DB::table('village_neighbors')->insert(['hex_id' => '882e60eaa1fffff', 'neighbor_hex_id' => self::CENTER_A]);
        $url = '/api/villages/'.self::CENTER_A.'/travel';
        $far = $this->getJson($url)->assertOk()->assertJsonPath('characters.0.distance', 173)
            ->assertJsonPath('characters.0.range', 3)->json('characters.0');
        $this->postJson($url.'/'.$id, $far)->assertUnprocessable();
        DB::table('villages')->where('id', 8)->update(['hex_id' => '882e6105e7fffff']);
        DB::table('village_neighbors')->where('hex_id', '882e60eaa1fffff')->update(['hex_id' => '882e6105e7fffff']);
        $center = Village::where('hex_id', self::CENTER_A)->firstOrFail();
        $outer = Village::where('hex_id', self::RING_A[0])->firstOrFail();
        // 空き地へ移動し、その後そこに村ができても周囲の開発可能なマスへ移動できる。
        foreach ([$center, $outer] as $target) {
            $url = '/api/villages/'.$target->hex_id;
            $this->getJson($url)->assertOk()->assertJsonPath('can_station', true)->assertJsonPath('can_join', false);
            $quote = $this->getJson($url.'/travel')->assertOk()->assertJsonPath('characters.0.unavailable', null)->json('characters.0');
            $this->postJson($url.'/travel/'.$id, $quote)->assertOk();
            $this->travel($quote['seconds'])->seconds();
            $this->getJson($url.'?with_stationed_preview=1')->assertOk()->assertJsonPath('stationed_preview.0.id', $id);
            $this->assertSame($target->id, Character::findOrFail($id)->village_id);
            $this->assertSame(8, $owner->fresh()->village_id);
            if ($target === $center) {
                $this->actingAs(User::create(['name' => '開村者']));
                $this->postJson($url.'/found', ['version' => $this->getJson($url.'/selection')->json('version')])->assertOk();
                $this->actingAs($owner);
            }
        }
        $this->getJson('/api/villages/'.self::RING_A[2].'/travel')->assertUnprocessable();
    }

    public function test_each_entered_farm_uses_its_own_mastery_and_the_same_territory_bonus(): void
    {
        // 農場3マスのうち2つが所属村の周辺。最後の平地には農場の10%を適用しない。
        DB::table('terrains')->insert(['code' => 'farm', 'name' => '農場', 'movement_cost' => 10]);
        DB::table('terrains')->where('code', 'plain')->update(['movement_cost' => 10]);
        $path = ['882e60eaa1fffff', 'test10', 'test11', 'test12', '882e60eaa3fffff'];
        foreach ([10, 11, 12] as $id) {
            DB::table('villages')->insert(['id' => $id, 'terrain_code' => 'farm', 'hex_id' => 'test'.$id,
                'latitude' => 34.7, 'longitude' => 135.5, 'center_village_id' => $id === 12 ? null : 8]);
        }
        foreach (array_slice($path, 1) as $i => $hex) {
            DB::table('village_neighbors')->insert(['hex_id' => $path[$i], 'neighbor_hex_id' => $hex]);
        }
        $owner = User::create(['name' => '旅人']);
        $owner->forceFill(['village_id' => 8])->save();
        DB::table('characters')->insert(['user_id' => $owner->id, 'slot' => 1, 'name' => '妖精',
            'level' => 1, 'specialty' => 2, 'village_id' => 8]);
        $url = '/api/villages/'.$path[4].'/travel';
        $old = $this->actingAs($owner)->getJson($url)->assertOk()->assertJsonPath('characters.0.seconds', 370)->json('characters.0');
        foreach ([10 => 1000, 11 => 1000, 12 => 9000] as $id => $bps) {
            DB::table('user_hunting_masteries')->insert(['user_id' => $owner->id, 'target_id' => $id, 'mastery_bps' => $bps]);
        }
        foreach ([11 => 1300, 12 => 9000] as $id => $bps) {
            DB::table('village_hunting_masteries')->insert(['home_id' => 8, 'target_id' => $id, 'mastery_bps' => $bps]);
        }
        // 80 + 67 + 20 + 100。再見積もりで変わった時刻と同じ区間を再読み込みでも使う。
        $this->postJson($url.'/'.$old['id'], $old)->assertConflict();
        $new = $this->getJson($url)->assertOk()->assertJsonPath('characters.0.seconds', 267)->json('characters.0');
        $this->postJson($url.'/'.$new['id'], $new)->assertOk()->assertJsonPath('characters.0.travel_path', $path);
        $this->getJson('/api/initial-data')->assertOk()->assertJsonPath('characters.0.travel_path', $path)
            ->assertJsonPath('characters.0.travel_offsets', [80 / 267, 147 / 267, 167 / 267, 1]);
    }

    public function test_mastery_can_make_a_longer_path_faster_without_rounding_each_step(): void
    {
        // 直行側の中間は10秒。迂回側の中間2マスは4.5秒ずつで、片道の合計にして初めて丸める。
        $home = '882e60eaa1fffff';
        $target = '882e60eaa3fffff';
        foreach ([10, 11, 12] as $id) {
            DB::table('villages')->insert(['id' => $id, 'terrain_code' => 'plain', 'hex_id' => 'test'.$id,
                'latitude' => 34.7, 'longitude' => 135.5]);
        }
        foreach ([[$home, 'test10'], ['test10', $target], [$home, 'test11'], ['test11', 'test12'], ['test12', $target]] as [$a, $b]) {
            DB::table('village_neighbors')->insert(['hex_id' => $a, 'neighbor_hex_id' => $b]);
        }
        $owner = User::create(['name' => '旅人']);
        $owner->forceFill(['village_id' => 8])->save();
        DB::table('characters')->insert(['user_id' => $owner->id, 'slot' => 1, 'name' => '妖精',
            'level' => 1, 'specialty' => 2, 'village_id' => 8]);
        $url = '/api/villages/'.$target.'/travel';
        $this->actingAs($owner)->getJson($url)->assertOk()->assertJsonPath('characters.0.seconds', 20)
            ->assertJsonPath('characters.0.path', [$home, 'test10', $target]);
        foreach ([11, 12] as $id) {
            DB::table('user_hunting_masteries')->insert(['user_id' => $owner->id, 'target_id' => $id, 'mastery_bps' => 5500]);
        }
        $this->getJson($url)->assertOk()->assertJsonPath('characters.0.seconds', 19)
            ->assertJsonPath('characters.0.path', [$home, 'test11', 'test12', $target]);
    }

    public function test_candidates_show_and_sort_by_the_steps_on_the_actual_travel_path(): void
    {
        DB::table('terrains')->insert(['code' => 'mud', 'name' => '泥地', 'movement_cost' => 8]);
        foreach ([10 => 'mud', 11 => 'plain', 12 => 'plain'] as $id => $terrain) {
            DB::table('villages')->insert(['id' => $id, 'terrain_code' => $terrain, 'hex_id' => 'test'.$id,
                'latitude' => 34.7, 'longitude' => 135.5]);
        }
        $from = '882e60eaa1fffff';
        $to = '882e60eaa3fffff';
        foreach ([[$from, 'test10'], ['test10', $to], [$from, 'test11'], ['test11', 'test12'], ['test12', $to]] as [$a, $b]) {
            DB::table('village_neighbors')->insert(['hex_id' => $a, 'neighbor_hex_id' => $b]);
        }
        $routes = app(\App\Services\VillageTravelRoutes::class);
        $detour = [$from, 'test11', 'test12', $to];
        // 村のないマスでも can_pass が有効なら経路の途中として通れる。
        DB::table('villages')->whereIn('id', [11, 12])->update(['is_developable' => false]);
        $this->assertSame(['steps' => 3, 'seconds' => 30, 'path' => $detour, 'distance' => 1], $routes->toDestination(9, [8])[8]);
        $this->assertSame([], $routes->toDestination(8, [9]));

        $owner = User::create(['name' => '旅人']);
        $owner->forceFill(['village_id' => 8])->save();
        foreach ([8, 10, 9, 11] as $slot => $origin) {
            DB::table('characters')->insert(['user_id' => $owner->id, 'slot' => $slot + 1,
                'name' => '妖精', 'level' => 5 + $slot, 'specialty' => $slot === 1 ? 2 : 1, 'village_id' => $origin]);
        }
        $response = $this->actingAs($owner)->getJson('/api/villages/'.$to.'/travel')->assertOk();
        $this->assertSame([9, 10, 11, 8], array_column($response->json('characters'), 'origin_id'));
        $this->assertSame([0, 1, 2, 3], array_column($response->json('characters'), 'steps'));
        $this->assertSame([1, 2, 1, 1], array_column($response->json('characters'), 'specialty'));
        $this->assertSame([7, 6, 8, 5], array_column($response->json('characters'), 'level'));
        $response->assertJsonPath('characters.0.unavailable', 'ここに駐屯中');
        $this->getJson('/api/villages/'.$to.'/fairies')->assertOk()
            ->assertJsonPath('data.0.home_name', '若葉村')->assertJsonPath('data.0.steps', 3);

        $candidate = $response->json('characters.3');
        $this->assertSame($detour, $candidate['path']);
        $changedPreview = array_merge($candidate, ['path' => [$from, 'test10', $to]]);
        $this->postJson('/api/villages/'.$to.'/travel/'.$candidate['id'], $changedPreview)
            ->assertConflict()->assertJsonPath('message', '移動経路が変わりました。選び直してください。');
        $this->postJson('/api/villages/'.$to.'/travel/'.$candidate['id'], $candidate)->assertOk()
            ->assertJsonPath('characters.0.travel_path', $detour);

        // 泥地経由も30秒になったら、同じ所要時間のうち短い2マス経路を採用する。
        DB::table('terrains')->where('code', 'mud')->update(['movement_cost' => 2]);
        $this->assertSame(['steps' => 2, 'seconds' => 30, 'path' => [$from, 'test10', $to], 'distance' => 1], $routes->toDestination(9, [8])[8]);
    }

    public function test_village_counts_and_rosters_switch_at_arrival_and_preserve_the_scheduled_time(): void
    {
        $this->freezeSecond();
        $home = '/api/villages/882e60eaa1fffff';
        $away = '/api/villages/882e60eaa3fffff';
        $this->actingAs(User::create(['name' => '村人']))->postJson($home.'/join')->assertOk();
        $this->postJson('/api/characters', ['name' => '小春', 'specialty' => 2])->assertOk();
        $fairy = Character::firstOrFail();
        $this->assertTrue(now()->equalTo($fairy->stationed_at));
        $this->getJson($home.'/fairies')->assertOk()->assertJsonPath('data.0.steps', 0);
        DB::table('village_neighbors')->insert(['hex_id' => '882e60eaa1fffff', 'neighbor_hex_id' => '882e60eaa3fffff']);
        $this->postJson($away.'/travel/'.$fairy->id, ['origin_id' => 8, 'seconds' => 10])->assertOk();
        $arrival = $fairy->fresh()->arrives_at;
        $this->assertNull($fairy->fresh()->stationed_at);
        foreach ([$home, $away] as $url) {
            $this->getJson($url)->assertOk()->assertJsonPath('stationed_characters_count', 0);
            $this->getJson($url.'/fairies')->assertOk()->assertJsonCount(0, 'data');
        }
        $this->travel(30)->seconds();
        $this->getJson($away.'/fairies')->assertOk()->assertJsonPath('data.0.id', $fairy->id)->assertJsonPath('data.0.steps', 1);
        $this->getJson($away)->assertOk()->assertJsonPath('stationed_characters_count', 1);
        $this->getJson($home)->assertOk()->assertJsonPath('stationed_characters_count', 0);
        $this->assertTrue($arrival->equalTo($fairy->fresh()->stationed_at));
    }

    public function test_rosters_page_in_date_order_with_id_tiebreak_and_unknown_dates_last(): void
    {
        $url = '/api/villages/882e60eaa1fffff';
        $this->getJson($url.'/residents')->assertUnauthorized();
        $this->getJson($url.'/fairies')->assertUnauthorized();
        $viewer = User::create(['name' => '閲覧者']);
        $this->actingAs($viewer);
        $this->getJson($url.'/residents?cursor=invalid')->assertUnprocessable();
        $expected = [];
        foreach ([null, ...array_fill(0, 50, '2026-11-20 12:00:00'), '2026-11-01 10:00:00'] as $i => $date) {
            $owner = User::create(['name' => '村人'.$i]);
            $owner->forceFill(['village_id' => 8, 'village_joined_at' => $date, 'avatar' => 'portrait.webp'])->save();
            $character = Character::forceCreate(['user_id' => $owner->id, 'village_id' => 8, 'name' => '妖精'.$i,
                'slot' => 1, 'specialty' => 1, 'stationed_at' => $date]);
            $expected['residents'][] = $owner->id;
            $expected['fairies'][] = $character->id;
        }
        foreach ($expected as $kind => $ids) {
            $first = $this->getJson($url.'/'.$kind)->assertOk()->assertJsonCount(50, 'data');
            if ($kind === 'residents') {
                $first->assertJsonPath('data.0.joined_on', '2026-11-01')->assertJsonMissingPath('data.0.email');
                $this->assertStringEndsWith('/storage/users/'.$ids[51].'/portrait.webp', $first->json('data.0.avatar_url'));
            }
            $second = $this->getJson($url.'/'.$kind.'?cursor='.urlencode($first->json('next_cursor')))
                ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('next_cursor', null);
            $this->assertSame([$ids[51], ...array_slice($ids, 1, 50), $ids[0]],
                array_column([...$first->json('data'), ...$second->json('data')], 'id'));
        }
    }

    public function test_stationed_at_migration_preserves_existing_fairies_without_guessing_arrival_dates(): void
    {
        $migration = require database_path('migrations/2026_12_05_040000_add_stationed_at_to_characters.php');
        $migration->down();
        $owner = User::create(['name' => '村人']);
        // 入村済みで、過去の駐屯開始日だけが不明なケース。
        $owner->forceFill(['village_id' => 8])->save();
        $id = DB::table('characters')->insertGetId(['user_id' => $owner->id, 'slot' => 1, 'name' => '若葉',
            'specialty' => 2, 'village_id' => 8, 'created_at' => '2026-11-01 12:00:00']);
        $migration->up();
        $this->assertDatabaseHas('characters', ['id' => $id, 'village_id' => 8, 'stationed_at' => null]);
        $this->actingAs($owner)->getJson('/api/villages/882e60eaa1fffff')->assertJsonPath('stationed_characters_count', 1);
    }

    public function test_travel_migration_rolls_back_without_changing_the_stationed_village(): void
    {
        $this->actingAs(User::create(['name' => '旅人']));
        $this->postJson('/api/villages/882e60eaa1fffff/join')->assertOk();
        $this->postJson('/api/characters', ['name' => '小春', 'specialty' => 1])->assertOk();
        $migration = require database_path('migrations/2026_12_02_020000_add_travel_to_characters.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('characters', 'destination_village_id'));
        $migration->up();
        $this->assertDatabaseHas('characters', ['village_id' => 8, 'destination_village_id' => null, 'arrives_at' => null]);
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

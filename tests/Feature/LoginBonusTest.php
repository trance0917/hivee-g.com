<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\LoginBonus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class LoginBonusTest extends TestCase
{
    private const API = '/api/world/login-bonus';
    private const SETTINGS = '/settings/login-bonuses';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->withoutVite();
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('text_id')->nullable();
            $table->softDeletes();
        });
        DB::table('users')->insert([['id' => 1, 'name' => '村人'], ['id' => 2, 'name' => '村民']]);
        foreach (['010000_create_item_categories_table', '010001_create_items_table', '010003_create_user_items_table'] as $file) {
            (require database_path("migrations/2026_11_30_{$file}.php"))->up();
        }
        Schema::table('items', fn (Blueprint $table) => $table->string('rarity')->default('normal'));
        DB::table('item_categories')->insert(['id' => 1, 'code' => 'consumable', 'name' => '消耗品']);
        foreach (['twin_harvest_bell', 'golden_harvest_bells', 'midnight_harvest_bells'] as $index => $code) {
            DB::table('items')->insert(['id' => $index + 1, 'code' => $code, 'category_id' => 1, 'name' => $code]);
        }
        (require database_path('migrations/2026_12_07_080000_create_login_bonus_tables.php'))->up();
        (require database_path('migrations/2026_12_08_010000_create_user_harvest_collection.php'))->up();
        (require database_path('migrations/2026_12_07_080001_register_login_bonus_rewards.php'))->up();
        config(['settings.username' => 'editor', 'settings.password' => 'test']);
    }

    public function test_tokyo_midnight_repeat_and_missed_day(): void
    {
        $this->postJson(self::API)->assertUnauthorized();
        $this->actingAs(User::findOrFail(1));
        $this->travelTo(CarbonImmutable::parse('2026-12-07T14:59:59Z'));
        DB::table('user_items')->insert(['user_id' => 1, 'item_id' => 1, 'quantity' => 200]);
        $this->postJson(self::API, ['user_id' => 2, 'day' => 30])->assertOk()
            ->assertJsonPath('date', '2026-12-07')->assertJsonPath('day', 1);
        $this->postJson(self::API)->assertOk()->assertJsonCount(1, 'rewards');
        $this->assertDatabaseCount('login_bonus_claims', 1);
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'quantity' => 201]);
        $this->travelTo(CarbonImmutable::parse('2026-12-07T15:00:00Z'));
        $this->postJson(self::API)->assertOk()->assertJsonPath('date', '2026-12-08')->assertJsonPath('day', 2);
        $this->travelTo(CarbonImmutable::parse('2026-12-09T15:00:00Z'));
        $this->postJson(self::API)->assertOk()->assertJsonPath('date', '2026-12-10')->assertJsonPath('day', 1)
            ->assertJsonPath('calendar.0.received', true)->assertJsonPath('calendar.1.received', false)
            ->assertJsonCount(100, 'calendar')->assertJsonCount(3, 'calendar.29.items')->assertJsonPath('calendar.30.items.0.id', 1);
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'quantity' => 203]);
        $this->assertDatabaseMissing('login_bonus_claims', ['user_id' => 2]);
    }

    public function test_full_reward_schedule_and_default_after_day_thirty(): void
    {
        $start = CarbonImmutable::parse('2026-12-01 12:00:00', 'Asia/Tokyo');
        $service = app(LoginBonus::class);
        for ($day = 1; $day <= 32; $day++) {
            $this->travelTo($start->addDays($day - 1));
            $receipt = $service->claim(1);
            $expected = match ($day) {
                5, 10, 26, 27, 28, 29 => [2],
                15 => [3],
                30 => [1, 2, 3],
                default => [1],
            };
            $this->assertSame($day, $receipt['day']);
            $this->assertSame($expected, array_column($receipt['rewards'], 'id'), "Day $day");
            $this->assertSame(array_fill(0, count($expected), 1), array_column($receipt['rewards'], 'quantity'));
            if ($day === 29) {
                $this->assertSame([1, 2, 3], array_column($receipt['tomorrow'], 'id'));
            }
        }
        $this->assertDatabaseCount('login_bonus_claims', 32);
    }

    public function test_admin_can_edit_milestones_and_default_without_changing_received_items(): void
    {
        $this->get(self::SETTINGS)->assertUnauthorized();
        $this->withBasicAuth('editor', 'test')->get(self::SETTINGS.'?day=100')->assertOk()->assertSee('100日目の報酬');
        $this->put(self::SETTINGS, ['day' => 0, 'items' => [['item_id' => 2, 'quantity' => 4]]])->assertRedirect();
        $this->put(self::SETTINGS, ['day' => 100, 'items' => [
            ['item_id' => 1, 'quantity' => 3], ['item_id' => 3, 'quantity' => 2],
        ]])->assertRedirect();
        $this->putJson(self::SETTINGS, ['day' => 100, 'items' => [
            ['item_id' => 1, 'quantity' => 0], ['item_id' => 1, 'quantity' => 1],
        ]])->assertUnprocessable();
        $this->deleteJson(self::SETTINGS, ['day' => 0])->assertUnprocessable();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00', 'Asia/Tokyo'));
        DB::table('login_bonus_claims')->insert(['user_id' => 1, 'login_date' => '2026-12-06',
            'streak_day' => 99, 'rewards' => '[]', 'granted_at' => now()->subDay()]);
        $this->actingAs(User::findOrFail(1));
        $this->postJson(self::API)->assertOk()->assertJsonPath('day', 100)->assertJsonCount(2, 'rewards')
            ->assertJsonPath('rewards.0.quantity', 3)->assertJsonPath('rewards.1.quantity', 2)
            ->assertJsonPath('tomorrow.0.id', 2)->assertJsonPath('tomorrow.0.quantity', 4);
        $this->delete(self::SETTINGS, ['day' => 100])->assertRedirect();
        $this->postJson(self::API)->assertOk()->assertJsonCount(2, 'rewards')
            ->assertJsonPath('calendar.0.day', 51)->assertJsonPath('calendar.49.received', true)
            ->assertJsonPath('calendar.49.items.0.quantity', 3)->assertJsonPath('calendar.50.items.0.quantity', 4);
        $this->travel(1)->day();
        $this->postJson(self::API)->assertOk()->assertJsonPath('day', 101)->assertJsonPath('rewards.0.quantity', 4);
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'item_id' => 1, 'quantity' => 3]);
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'item_id' => 2, 'quantity' => 4]);
    }

    public function test_failed_receipt_rolls_back_stock_and_can_be_retried(): void
    {
        $this->actingAs(User::findOrFail(1));
        DB::statement("CREATE TRIGGER refuse_receipt BEFORE INSERT ON login_bonus_claims BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->postJson(self::API)->assertInternalServerError();
        $this->assertDatabaseCount('user_items', 0);
        DB::statement('DROP TRIGGER refuse_receipt');
        $this->postJson(self::API)->assertOk()->assertJsonPath('day', 1);
        $this->assertDatabaseHas('user_items', ['user_id' => 1, 'quantity' => 1]);
    }
}

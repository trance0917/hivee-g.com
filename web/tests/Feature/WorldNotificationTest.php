<?php

namespace Tests\Feature;

use App\Events\WorldNotificationCreated;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class WorldNotificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if ($socket = getenv('FOLLOW_TEST_SOCKET')) {
            $this->assertMatchesRegularExpression('~^/tmp/hivee-shop-mysql\.[A-Za-z0-9]+/mysql\.sock$~D', $socket);
            config(['database.default' => 'mysql', 'database.connections.mysql.unix_socket' => $socket,
                'database.connections.mysql.database' => 'follow_test', 'database.connections.mysql.username' => 'root',
                'database.connections.mysql.password' => '', 'database.connections.mysql.url' => null]);
        }
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('text_id');
            $table->string('avatar')->nullable();
            $table->softDeletes();
        });
        (require database_path('migrations/2026_10_13_233548_create_notifications_table.php'))->up();
        (require database_path('migrations/2026_12_07_010000_create_user_follows.php'))->up();
        foreach ([1, 2, 3] as $id) {
            DB::table('users')->insert(['id' => $id, 'name' => '村人'.$id, 'text_id' => 'resident'.$id]);
        }
        Event::fake([WorldNotificationCreated::class]);
    }

    public function test_only_first_follow_notifies_and_restoring_preserves_the_original_relationship(): void
    {
        $url = '/api/world/users/2/follow';
        $this->putJson($url)->assertUnauthorized();
        $this->actingAs(User::findOrFail(1));
        $this->putJson('/api/world/users/1/follow')->assertUnprocessable();
        $this->deleteJson($url)->assertOk();
        $this->putJson($url)->assertOk()->assertJsonPath('followers', 1)->assertJsonPath('is_following', true);
        $followId = DB::table('user_follows')->value('id');
        $this->putJson($url)->assertOk()->assertJsonPath('followers', 1);
        $this->getJson('/api/world/users/2/connections?list=followers')->assertOk()->assertJsonPath('members.0.text_id', 'resident1');
        $this->deleteJson($url)->assertOk()->assertJsonPath('followers', 0);
        $this->getJson('/api/world/users/1/connections?list=following')->assertOk()->assertJsonCount(0, 'members');
        $this->assertSoftDeleted('user_follows', ['id' => $followId]);
        $this->putJson($url)->assertOk();
        $this->assertDatabaseHas('user_follows', ['id' => $followId, 'deleted_at' => null]);
        $this->assertDatabaseCount('user_follows', 1);
        $this->assertDatabaseCount('notifications', 1);
        Event::assertDispatched(WorldNotificationCreated::class, fn ($event) =>
            $event->broadcastOn()->name === 'private-notifications.user.2'
            && $event->broadcastWith()['target'] === ['kind' => 'user', 'id' => 1]);
        Event::assertDispatchedTimes(WorldNotificationCreated::class, 1);
        $this->actingAs(User::findOrFail(2))->putJson('/api/world/users/1/follow')->assertOk();
        $this->assertDatabaseCount('notifications', 2);
    }

    public function test_bell_history_and_read_state_are_private_and_do_not_republish_to_chat(): void
    {
        $one = User::findOrFail(1);
        $two = User::findOrFail(2);
        $this->actingAs($one)->putJson('/api/world/users/2/follow')->assertOk();
        $this->actingAs($two)->putJson('/api/world/users/1/follow')->assertOk();
        $notice = $this->getJson('/api/world/notifications')->assertOk()
            ->assertJsonCount(1, 'notices')->assertJsonPath('notices.0.target.id', 1)->json('notices.0.id');
        $this->getJson('/api/world/notifications/unread')->assertJsonPath('unread_count', 1);
        $this->actingAs($one)->putJson('/api/world/notifications/read', ['ids' => [$notice]])->assertOk()->assertJsonPath('unread_count', 1);
        $this->actingAs($two)->getJson('/api/world/notifications')->assertJsonPath('notices.0.read_at', null);
        $this->putJson('/api/world/notifications/read', ['ids' => [$notice]])->assertOk()->assertJsonPath('unread_count', 0);
        $when = Notification::findOrFail($notice)->read_at;
        $this->travel(5)->minutes();
        $this->putJson('/api/world/notifications/read', ['ids' => [$notice]])->assertOk()->assertJsonPath('unread_count', 0);
        $this->assertEquals($when, Notification::findOrFail($notice)->read_at);
        $this->actingAs(User::findOrFail(3))->getJson('/api/world/notifications')->assertJsonCount(0, 'notices');
        Event::assertDispatchedTimes(WorldNotificationCreated::class, 2);
    }

    public function test_mark_all_reads_older_pages_only_for_the_signed_in_user(): void
    {
        $url = '/api/world/notifications/read-all';
        $this->putJson($url)->assertUnauthorized();
        $notice = ['notification_type' => Notification::TYPE_FOLLOW, 'user_id' => 1];
        DB::table('notifications')->insert(array_fill(0, 35, $notice));
        DB::table('notifications')->insert(array_merge($notice, ['user_id' => 2]));
        $previous = now()->subDay()->startOfSecond();
        $alreadyRead = DB::table('notifications')->insertGetId($notice + ['read_at' => $previous]);

        $this->actingAs(User::findOrFail(1))->putJson($url)->assertOk()->assertJsonPath('unread_count', 0);
        $this->assertSame(0, Notification::where('user_id', 1)->whereNull('read_at')->count());
        $this->assertSame(1, Notification::where('user_id', 2)->whereNull('read_at')->count());
        $this->travel(5)->minutes();
        $this->putJson($url)->assertOk()->assertJsonPath('unread_count', 0);
        $this->assertTrue(Notification::findOrFail($alreadyRead)->read_at->equalTo($previous));
        Event::assertNotDispatched(WorldNotificationCreated::class);
    }

    public function test_simultaneous_first_follow_requests_create_one_notification(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('同時申込みの検証にはpcntlを使用します。');
        }
        // 通常のSQLiteインメモリ接続はプロセス間で共有できないため、テスト用DBを複製する。
        $file = null;
        if (DB::connection()->getDriverName() === 'sqlite') {
            $file = tempnam(sys_get_temp_dir(), 'hivee-follow-');
            DB::statement('VACUUM INTO ?', [$file]);
            config(['database.connections.sqlite.database' => $file]);
        }
        DB::purge();
        $workers = [];
        try {
            for ($i = 0; $i < 2; $i++) {
                [$start, $signal] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
                $pid = pcntl_fork();
                if ($pid === 0) {
                    fclose($signal);
                    fread($start, 1);
                    try {
                        $this->actingAs(User::findOrFail(1))->putJson('/api/world/users/2/follow')->assertOk();
                        exit(0);
                    } catch (\Throwable $error) {
                        fwrite(STDERR, $error->getMessage());
                        exit(1);
                    }
                }
                $this->assertGreaterThan(0, $pid);
                fclose($start);
                $workers[] = [$pid, $signal];
            }
            foreach ($workers as [, $signal]) {
                fwrite($signal, '1');
                fclose($signal);
            }
            foreach ($workers as [$pid]) {
                pcntl_waitpid($pid, $status);
                $this->assertSame(0, pcntl_wexitstatus($status));
            }
            $this->assertDatabaseCount('user_follows', 1);
            $this->assertDatabaseCount('notifications', 1);
        } finally {
            DB::disconnect();
            if ($file !== null) {
                unlink($file);
            }
        }
    }

    public function test_rolling_back_first_follow_discards_both_the_record_and_live_event(): void
    {
        $this->actingAs(User::findOrFail(1));
        DB::beginTransaction();
        try {
            $this->putJson('/api/world/users/2/follow')->assertOk();
            $this->assertDatabaseCount('notifications', 1);
            Event::assertNotDispatched(WorldNotificationCreated::class);
        } finally {
            DB::rollBack();
        }
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('user_follows', 0);
        Event::assertNotDispatched(WorldNotificationCreated::class);
    }
}

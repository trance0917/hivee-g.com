<?php

namespace Tests\Feature;

use App\Events\ChatReactionChanged;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

final class ChatReactionTest extends TestCase
{
    private const ENDPOINT = '/api/chat/reactions';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->freezeSecond();
        Event::fake([ChatReactionChanged::class]);

        // 認可で参照する最小限の村・駐屯・討伐データを置き、リアクションの主キーと外部キーは本体のものを使う。
        DB::unprepared(<<<'SQL'
            CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, text_id TEXT, village_id INTEGER, deleted_at TEXT);
            CREATE TABLE villages (id INTEGER PRIMARY KEY, center_village_id INTEGER, disbands_at TEXT);
            CREATE TABLE characters (id INTEGER PRIMARY KEY, user_id INTEGER, village_id INTEGER, specialty INTEGER,
                destination_village_id INTEGER, station_lost INTEGER DEFAULT 0, boss_sortie_id INTEGER, harvest_expedition_id INTEGER, stationed_at TEXT);
            CREATE TABLE chat_messages (id INTEGER PRIMARY KEY, type INTEGER, user_id INTEGER, target_id INTEGER, recipient_user_id INTEGER, deleted_at TEXT);
            CREATE TABLE chat_normal_readers (message_id INTEGER, user_id INTEGER);
            CREATE TABLE boss_messages (id INTEGER PRIMARY KEY, user_id INTEGER, event_id INTEGER);
            CREATE TABLE boss_sorties (event_id INTEGER, user_id INTEGER);
            CREATE TABLE boss_events (id INTEGER PRIMARY KEY, next_at INTEGER, ended_at INTEGER);
            CREATE TABLE user_mutes (user_id INTEGER, muted_user_id INTEGER);
            INSERT INTO users (id, name, village_id) VALUES (1, '本人', 10), (2, '発言者', 10), (3, '他村', 20);
            INSERT INTO villages (id, center_village_id) VALUES (10,10), (20,20), (21,20);
            INSERT INTO characters (id, user_id, village_id, specialty) VALUES (1,1,21,1), (2,1,20,1);
            INSERT INTO chat_messages (id, type, user_id, target_id, recipient_user_id) VALUES
                (1,2,2,10,NULL), (2,3,2,NULL,NULL), (3,4,2,NULL,1), (4,1,2,NULL,NULL),
                (5,9,3,20,NULL), (6,5,2,10,NULL), (7,2,3,20,NULL);
            INSERT INTO chat_normal_readers VALUES (4,1), (4,2);
            INSERT INTO boss_messages VALUES (1,2,1), (2,NULL,1), (3,2,2);
            INSERT INTO boss_sorties VALUES (1,1), (1,1), (1,2), (2,2);
        SQL);
        DB::table('boss_events')->insert([
            ['id' => 1, 'next_at' => now()->timestamp + 100],
            ['id' => 2, 'next_at' => now()->timestamp + 100],
        ]);
        (require database_path('migrations/2026_11_01_130600_create_chat_bans_table.php'))->up();
        (require database_path('migrations/2026_12_27_120300_create_chat_reactions.php'))->up();
    }

    private function react(int $message, ?string $reaction = 'like', string $source = 'chat')
    {
        return $this->putJson(self::ENDPOINT, ['source' => $source, 'message_id' => $message, 'reaction' => $reaction]);
    }

    public function test_put_is_idempotent_and_the_two_message_tables_have_independent_ids(): void
    {
        $this->react(1)->assertUnauthorized();
        $this->actingAs(User::findOrFail(1));
        $this->react(1)->assertOk()->assertJsonPath('counts.like', 1)->assertJsonPath('mine', 'like');
        $this->react(1)->assertOk()->assertJsonPath('counts.like', 1);
        Event::assertDispatchedTimes(ChatReactionChanged::class, 1);
        $this->react(1, 'thanks')->assertOk()->assertJsonMissingPath('counts.like');
        $this->react(1, 'cheer', 'boss')->assertOk();
        $this->assertDatabaseCount('chat_message_reactions', 1);
        $this->assertDatabaseCount('boss_message_reactions', 1);
        $this->actingAs(User::findOrFail(2));
        $this->react(1, 'thanks')->assertOk()->assertJsonPath('counts.thanks', 2);
        $this->postJson(self::ENDPOINT.'/query', ['chat' => [1, 3], 'boss' => [1]])
            ->assertOk()->assertJsonPath('chat.1.mine', 'thanks')->assertJsonMissingPath('chat.3')
            ->assertJsonPath('boss.1.counts.cheer', 1)->assertJsonPath('boss.1.mine', null);
        $this->react(1, null)->assertOk()->assertJsonPath('counts.thanks', 1)->assertJsonPath('mine', null);
        $this->react(1, null)->assertOk()->assertJsonPath('counts.thanks', 1);
        $this->react(1, 'invalid')->assertUnprocessable();
        $this->postJson(self::ENDPOINT.'/query', ['chat' => range(1, 101)])->assertUnprocessable();
    }

    public function test_membership_private_messages_normal_readers_plaza_and_legacy_messages_are_isolated(): void
    {
        $this->actingAs(User::findOrFail(1));
        foreach ([1, 2, 3, 4, 5] as $id) {
            $this->react($id)->assertOk();
        }
        $this->react(6)->assertUnprocessable();
        $this->react(7)->assertUnprocessable();
        $plaza = new ChatReactionChanged('chat', 5, 1);
        $this->assertCount(2, $plaza->broadcastOn());
        DB::table('characters')->where('id', 1)->update(['destination_village_id' => 10]);
        $this->react(5, 'leaf')->assertOk();
        // 最後の妖精が出発したら、過去の自分の反応も照会・変更できず配信対象から外れる。
        DB::table('characters')->where('id', 2)->update(['boss_sortie_id' => 1]);
        $this->react(5, null)->assertUnprocessable();
        $this->postJson(self::ENDPOINT.'/query', ['chat' => [5]])->assertOk()->assertJsonMissingPath('chat.5');
        $this->assertCount(1, $plaza->broadcastOn());
        $this->actingAs(User::findOrFail(3));
        foreach ([1, 3, 4] as $id) {
            $this->react($id)->assertUnprocessable();
        }
        $this->postJson(self::ENDPOINT.'/query', ['chat' => [1, 2, 3, 4]])->assertOk()
            ->assertJsonCount(1, 'chat')->assertJsonPath('chat.2.counts.like', 1);
    }

    public function test_mute_ban_deleted_lines_and_closed_battles_are_rechecked(): void
    {
        $this->actingAs(User::findOrFail(1));
        $this->react(1)->assertOk();
        $this->react(1, 'wow', 'boss')->assertOk();
        $this->react(2, 'wow', 'boss')->assertUnprocessable();
        $this->react(3, 'wow', 'boss')->assertUnprocessable();
        $event = new ChatReactionChanged('boss', 1, 1);
        $this->assertSame(['source' => 'boss', 'message_id' => 1], $event->broadcastWith());
        $this->assertCount(2, $event->broadcastOn());
        DB::table('user_mutes')->insert(['user_id' => 2, 'muted_user_id' => 1]);
        $this->assertCount(1, $event->broadcastOn());
        $this->actingAs(User::findOrFail(2));
        $this->postJson(self::ENDPOINT.'/query', ['chat' => [1], 'boss' => [1]])->assertOk()
            ->assertJsonMissingPath('chat.1')->assertJsonMissingPath('boss.1');
        $this->actingAs(User::findOrFail(1));
        DB::table('chat_messages')->where('id', 1)->update(['deleted_at' => now()]);
        $this->react(1, 'thanks')->assertUnprocessable();
        DB::table('boss_events')->where('id', 1)->update(['next_at' => now()->timestamp]);
        $this->react(1, 'thanks', 'boss')->assertUnprocessable();
        DB::table('boss_events')->where('id', 1)->update(['ended_at' => now()->timestamp]);
        $this->react(1, 'thanks', 'boss')->assertOk();
        $this->travel(6)->hours();
        $this->react(1, 'leaf', 'boss')->assertUnprocessable();
        $this->assertSame([], $event->broadcastOn());
        DB::table('chat_bans')->insert(['user_id' => 1]);
        $this->react(2)->assertUnprocessable()->assertJsonValidationErrors('message');
        $this->postJson(self::ENDPOINT.'/query', ['chat' => [2]])->assertOk();
    }
}

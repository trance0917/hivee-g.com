<?php

namespace Tests\Feature;

use App\Events\BossAppeared;
use App\Models\BossEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\WorldFixture;
use Tests\TestCase;

final class BossAppearanceTest extends TestCase
{
    use WorldFixture { setUp as prepareWorld; }

    protected function setUp(): void
    {
        $this->prepareWorld();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        // 所属村と旅先を別の都道府県にし、GPS・表示範囲に依存せず配信先を照合する。
        DB::statement('ALTER TABLE villages ADD latitude FLOAT DEFAULT 34.5');
        DB::statement('ALTER TABLE villages ADD longitude FLOAT DEFAULT 135.5');
        DB::statement('ALTER TABLE villages ADD prefecture_id INTEGER');
        DB::statement('CREATE TABLE prefectures (id INTEGER PRIMARY KEY, name TEXT, deleted_at DATETIME)');
        DB::table('prefectures')->insert([['id' => 1, 'name' => '北海道'], ['id' => 47, 'name' => '沖縄県']]);
        DB::table('villages')->where('id', 1)->update(['prefecture_id' => 1]);
        DB::table('villages')->where('id', 2)->update(['prefecture_id' => 47]);
        Event::fake([BossAppeared::class]);
    }

    private function spawn(int $offset = 0): BossEvent
    {
        $start = now()->timestamp + $offset;

        return BossEvent::create([
            'village_id' => 2, 'rules' => ['name' => '衣蛸', 'code' => 'tomori', 'hp' => 10], 'hp' => 10,
            'visible_at' => $start - 3600, 'starts_at' => $start, 'ends_at' => $start + 3600,
            'next_at' => $start + 900, 'period' => 900,
        ]);
    }

    public function test_home_or_any_station_receives_one_chat_line_with_map_coordinates(): void
    {
        $event = $this->spawn();
        DB::table('users')->insert([
            ['id' => 3, 'name' => '地元', 'village_id' => 2],
            ['id' => 4, 'name' => '移転中', 'village_id' => 1],
            ['id' => 5, 'name' => '廃村', 'village_id' => 1],
            ['id' => 6, 'name' => '退会', 'village_id' => 2],
        ]);
        DB::table('users')->where('id', 6)->update(['deleted_at' => now()]);
        DB::table('characters')->insert([
            ['user_id' => 1, 'village_id' => 2], ['user_id' => 1, 'village_id' => 2],
            ['user_id' => 3, 'village_id' => 2],
        ]);
        DB::table('characters')->insert(['user_id' => 4, 'village_id' => 2, 'destination_village_id' => 1]);
        DB::table('characters')->insert(['user_id' => 5, 'village_id' => 2, 'station_lost' => true]);
        BossAppeared::announceDue();
        BossAppeared::announceDue();
        Event::assertDispatchedTimes(BossAppeared::class, 1);
        $notice = Event::dispatched(BossAppeared::class)->first()[0];
        $this->assertSame('boss-appeared', $notice->broadcastAs());
        $this->assertSame([
            'id' => $event->id, 'name' => '衣蛸', 'place' => '沖縄県 旅先',
            'hex' => 'away', 'lat' => 34.5, 'lng' => 135.5,
        ], $notice->broadcastWith());
        $this->assertEqualsCanonicalizing(['private-chat.user.1', 'private-chat.user.3'],
            array_map(strval(...), $notice->broadcastOn()));
        // キュー待ちで駐屯先が変わった人を外し、終了後の遅配も止める。
        DB::table('characters')->where('user_id', 1)->update(['village_id' => 1]);
        $this->assertSame(['private-chat.user.3'], array_map(strval(...), $notice->broadcastOn()));
        $event->update(['ended_at' => now()->timestamp]);
        $this->assertSame([], $notice->broadcastOn());
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('chat_messages', 0);
    }

    public function test_no_announcement_for_previews_old_events_finished_battles_or_unknown_regions(): void
    {
        $this->spawn(1);
        $this->spawn(-120);
        $this->spawn()->update(['ended_at' => now()->timestamp]);
        $this->spawn()->update(['hp' => 0]);
        BossAppeared::announceDue();
        DB::table('villages')->where('id', 2)->update(['prefecture_id' => null]);
        $this->spawn();
        BossAppeared::announceDue();
        Event::assertNotDispatched(BossAppeared::class);
    }
}

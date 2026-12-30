<?php

namespace Tests\Feature;

use App\Events\ChatRoomsChanged;
use App\Services\CharacterArrivals;
use App\Services\PlazaChat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\WorldFixture;
use Tests\TestCase;

final class ChatRoomSyncTest extends TestCase
{
    use WorldFixture;

    public function test_only_a_committed_change_reaches_the_owners_private_channels_once_without_any_content(): void
    {
        // 宛先だけを届ける。未確定・取り消し・対象なしの場合は他端末を更新しない。
        Event::fake([ChatRoomsChanged::class]);
        DB::beginTransaction();
        ChatRoomsChanged::notify(1);
        Event::assertNotDispatched(ChatRoomsChanged::class);
        DB::rollBack();
        ChatRoomsChanged::notify();
        Event::assertNotDispatched(ChatRoomsChanged::class);

        DB::transaction(static fn () => ChatRoomsChanged::notify(1, 1, 2));
        Event::assertDispatchedTimes(ChatRoomsChanged::class, 1);
        Event::assertDispatched(ChatRoomsChanged::class, static fn (ChatRoomsChanged $event) =>
            $event->broadcastAs() === 'chat-rooms-changed' && $event->broadcastWith() === []
            && array_column($event->broadcastOn(), 'name') === ['private-chat.user.1', 'private-chat.user.2']);
    }

    public function test_simultaneous_arrivals_refresh_the_plaza_once_and_include_the_surrounding_cells(): void
    {
        // 同じ所有者の2体が中心と周辺に同時到着。移動中・再精算では余分な通知を送らない。
        Event::fake([ChatRoomsChanged::class]);
        DB::table('villages')->insert(['id' => 3, 'name' => '周囲', 'hex_id' => 'ring', 'terrain_code' => 'plain', 'center_village_id' => 2]);
        DB::table('characters')->insert(['id' => 2, 'user_id' => 1, 'village_id' => 1]);
        $arrival = now()->addMinute();
        foreach ([1 => 2, 2 => 3] as $id => $destination) {
            DB::table('characters')->where('id', $id)->update(['destination_village_id' => $destination, 'arrives_at' => $arrival]);
        }
        $this->assertSame([], PlazaChat::stationOwners(2));
        $this->assertSame([1], PlazaChat::stationOwners(2, disbanding: true));
        $this->assertSame(0, CharacterArrivals::settle(1));
        Event::assertNotDispatched(ChatRoomsChanged::class);

        $this->travelTo($arrival);
        $this->assertSame(2, CharacterArrivals::settle(1));
        $this->assertSame(0, CharacterArrivals::settle(1));
        Event::assertDispatchedTimes(ChatRoomsChanged::class, 1);
        $this->assertSame([1], PlazaChat::stationOwners(2));
        $this->assertSame([1, 2], array_column(PlazaChat::rooms(1), 'village_id'));
        $this->assertSame(2, PlazaChat::rooms(1)[1]['stationed_count']);
    }
}

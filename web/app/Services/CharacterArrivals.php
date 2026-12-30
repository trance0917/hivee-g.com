<?php

namespace App\Services;

use App\Events\ChatRoomsChanged;
use App\Models\Character;
use App\Models\User;
use App\Models\Village;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CharacterArrivals
{
    /** 期限に達した所有者だけを抽出し、移籍・収穫と同じ順番でロックする。 */
    public static function settle(?int $userId = null, ?int $destinationVillageId = null): int
    {
        $at = now();
        $owners = Character::whereNotNull('destination_village_id')->where('arrives_at', '<=', $at)
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->when($destinationVillageId !== null, fn ($q) => $q->where('destination_village_id', $destinationVillageId))
            ->distinct()->pluck('user_id');
        $count = 0;
        foreach ($owners as $id) {
            $count += DB::transaction(function () use ($id, $at, $destinationVillageId) {
                $owner = User::withTrashed()->lockForUpdate()->find($id);
                return $owner ? self::settleForOwner($owner, $at, $destinationVillageId) : 0;
            }, 3);
        }
        return $count;
    }

    /** 呼出元が所有者行をロック済み。到着・荷下ろしは同じ取引で確定する。 */
    public static function settleForOwner(User $owner, Carbon $at, ?int $destinationVillageId = null): int
    {
        $fairies = Character::where('user_id', $owner->id)->whereNotNull('destination_village_id')
            ->where('arrives_at', '<=', $at)
            ->when($destinationVillageId !== null, fn ($q) => $q->where('destination_village_id', $destinationVillageId))
            ->orderBy('id')->lockForUpdate()->get();
        if ($fairies->isEmpty()) {
            return 0;
        }
        $villages = Village::with(['terrain' => fn ($q) => $q->sharedLock()])
            ->whereKey($fairies->pluck('destination_village_id')->unique()->values()->all())->sharedLock()->get()->keyBy('id');

        foreach ($fairies as $fairy) {
            $destination = $villages->get($fairy->destination_village_id);
            // 確定処理が遅れても、駐屯開始日時は予定どおりの到着時刻にする。
            $fairy->stationed_at = $fairy->arrives_at;
            // 遅れて処理しても、実際の到着予定から自然回復する。
            Bosses\FairyHealth::resume($fairy, $fairy->arrives_at->timestamp);
            // 移動中に開村や周辺への編入があっても、出発時と同じマスの駐屯条件で確定する。
            // 一斉移籍後に駐屯可否が変更されても、所属済みの新村に全員を到着させる。
            if (($destination && ($fairy->travel_path['transfer'] ?? false) && $destination->id === $owner->village_id)
                || $destination?->allowsStationing()) {
                $fairy->village_id = $destination->id;
            } elseif ($fairy->station_lost && $owner->village_id) {
                // 移動元も廃村になっていた場合は、現在の所属村を帰還先にする。
                $fairy->village_id = $owner->village_id;
            }
            if ($fairy->station_lost) {
                $fairy->station_lost = false;
            }
            if ($fairy->village_id === $owner->village_id) {
                WarehouseStock::unload($owner->id, $fairy->id);
            }
            // 旧ルールで出発した場合や移動中に駐屯できなくなった場合は、元の駐屯地に戻す。
            $fairy->destination_village_id = null;
            $fairy->departed_at = null;
            $fairy->arrives_at = null;
            $fairy->travel_path = null;
            $fairy->save();
        }
        // 同じ所有者の同時到着は一度に通知する。移籍先に全員で到着した場合も同じ。
        ChatRoomsChanged::notify($owner->id);

        return $fairies->count();
    }
}

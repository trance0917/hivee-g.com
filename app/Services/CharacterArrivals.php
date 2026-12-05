<?php

namespace App\Services;

use App\Models\Character;
use Illuminate\Support\Facades\DB;

class CharacterArrivals
{
    /** スケジューラと画面の再読込が重なっても、期限に達した移動だけを1文で確定する。 */
    public static function settle(?int $userId = null, ?int $destinationVillageId = null): int
    {
        return Character::query()->where('arrives_at', '<=', now())->whereNotNull('destination_village_id')
            ->when($userId !== null, fn ($query) => $query->where('user_id', $userId))
            ->when($destinationVillageId !== null, fn ($query) => $query->where('destination_village_id', $destinationVillageId))
            ->update([
                // 確定処理が遅れても予定どおりの到着順になるよう、リセット前の時刻を写す。
                'stationed_at' => DB::raw('arrives_at'),
                'village_id' => DB::raw('destination_village_id'),
                'destination_village_id' => null,
                'departed_at' => null,
                'arrives_at' => null,
                'travel_path' => null,
            ]);
    }
}

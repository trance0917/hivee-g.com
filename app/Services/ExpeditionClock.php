<?php

namespace App\Services;

use App\Models\Character;
use App\Models\EquipmentInstance;
use App\Models\HarvestExpedition;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class ExpeditionClock
{
    /** 各遷移を別取引にする。最古の期限をロックし、遅れて起動しても本来の到着順で限定在庫を配る。 */
    public function settle(): void
    {
        while (DB::transaction(function () {
            $trip = HarvestExpedition::where('next_at', '<=', now())->orderBy('next_at')->orderBy('id')->lockForUpdate()->first();
            if (! $trip) {
                return false;
            }
            switch ($trip->state) {
                case 'waiting':
                    $this->depart($trip, $trip->next_at);
                    break;
                case 'outbound':
                    app(ExpeditionHarvest::class)->resolve($trip);
                    if ($trip->harvest_seconds > 0) {
                        $trip->update(['state' => 'harvesting', 'next_at' => $trip->returnDepartureAt()]);
                        break;
                    }
                    // 0秒の地形は到着と同時に帰路につく。
                    // fall through
                case 'harvesting':
                    $trip->update(['state' => 'returning', 'next_at' => $trip->return_at]);
                    break;
                case 'returning':
                    $this->arrive($trip);
                    break;
                default:
                    throw new \LogicException('遠征の状態と期限が一致しません。');
            }

            return true;
        }, 5)) {
        }
    }

    /** 3体目の受付も募集締切も、ロックした同じ遠征に対して出発を確定する。 */
    public function depart(HarvestExpedition $trip, CarbonInterface $when): void
    {
        $members = $trip->members()->get();
        if ($members->isEmpty()) {
            $trip->update(['state' => 'cancelled', 'next_at' => null]);

            return;
        }
        foreach ($members as $m) {
            // 募集中に別の報酬でLvが変わっていれば、実際の出発時点の値を使う。
            $fairy = Character::lockForUpdate()->findOrFail($m->character_id);
            $fairy->stationed_at = null;
            $fairy->save();
            $m->update(['level' => $fairy->level, 'specialty' => $fairy->specialty->value]);
            ExpeditionSupplies::release($m, consume: true);
        }
        $party = $members->map(fn ($m) => ['level' => $m->level, 'specialty' => $m->specialty,
            'speed' => ExpeditionRules::speed(collect($m->equipment))]);
        $duration = fn ($leg) => ExpeditionRules::partySeconds($trip->route[$leg]['seconds'], $party);
        $arrival = $when->toImmutable()->addSeconds($duration('out'));
        $trip->update(['state' => 'outbound', 'departed_at' => $when, 'harvest_at' => $arrival,
            'next_at' => $arrival, 'return_at' => $arrival->addSeconds($trip->harvest_seconds + $duration('back'))]);
    }

    private function arrive(HarvestExpedition $trip): void
    {
        foreach ($trip->members as $member) {
            $owner = User::withTrashed()->lockForUpdate()->findOrFail($member->user_id);
            $fairy = Character::lockForUpdate()->findOrFail($member->character_id);
            foreach ($member->rewards as $reward) {
                $key = ['character_id' => $fairy->id, 'item_id' => $reward['item_id']];
                if ($reward['category'] === 'equipment') {
                    EquipmentInstance::grant($owner->id, $reward['item_id'], $reward['quantity'], $fairy->id);
                } elseif (! DB::table('character_items')->where($key)->increment('quantity', $reward['quantity'])) {
                    DB::table('character_items')->insert($key + ['quantity' => $reward['quantity']]);
                }
            }
            app(ExperienceService::class)->awardOnce($fairy, 'harvest_expedition', $member->id, $member->exp);
            if ($owner->village_id === $fairy->village_id) {
                WarehouseStock::unload($owner->id, $fairy->id);
            }
            $fairy->stationed_at = $trip->return_at;
            $fairy->harvest_expedition_id = null;
            $fairy->save();
        }
        $trip->update(['state' => 'done', 'next_at' => null]);
    }
}

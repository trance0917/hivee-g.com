<?php

namespace App\Services;

use App\Events\ChatRoomsChanged;
use App\Models\Character;
use App\Models\EquipmentInstance;
use App\Models\HarvestExpedition;
use App\Models\HarvestExpeditionMember;
use App\Models\Notification;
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
            // 廃村による所属先の解除と収穫時の村への加算を直列化する。
            if ($trip->state === 'outbound') {
                $trip->setRelation('members', $trip->members()->lockForUpdate()->get());
            }
            if ($trip->members->isEmpty()) {
                // 進行中に全員のアカウントが削除された遠征は、次の期限を塞がないよう閉じる。
                $trip->update(['state' => 'cancelled', 'next_at' => null]);
                return true;
            }
            switch ($trip->state) {
                case 'waiting':
                    $this->depart($trip, $trip->next_at);
                    break;
                case 'outbound':
                    $this->scheduleReturns($trip);
                    app(ExpeditionHarvest::class)->resolve($trip);
                    if ($trip->harvest_seconds > 0) {
                        $trip->update(['state' => 'harvesting', 'next_at' => $trip->returnDepartureAt()]);
                        break;
                    }
                    // 0秒の地形は到着と同時に帰路につく。
                    // fall through
                case 'harvesting':
                    $trip->update(['state' => 'returning', 'next_at' => $trip->members()->min('returns_at') ?? $trip->return_at]);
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

    public function startMember(HarvestExpeditionMember $member, CarbonInterface $when): void
    {
        $owner = User::withTrashed()->lockForUpdate()->findOrFail($member->user_id);
        $fairy = Character::lockForUpdate()->findOrFail($member->character_id);
        // 出発待ちの間は駐屯中。収穫に出た時点で自然回復を止める。
        Bosses\FairyHealth::pause($fairy, $owner->village_id, $when->timestamp);
        $fairy->stationed_at = null;
        $fairy->save();
        // 予約時には広場を残し、主催者・途中参加者とも実際の出発で端末に再確認させる。
        ChatRoomsChanged::notify($owner->id);
        $mastery = HuntingMastery::forTarget($owner->id, $owner->village_id, $member->expedition->target_id);
        $member->update(['level' => $fairy->level, 'specialty' => $fairy->specialty->value,
            'home_id' => $owner->village_id, 'departed_at' => $when,
            'personal_start_bps' => $mastery['personal_bps'], 'tree_start_bps' => $mastery['village_bps']]);
        ExpeditionSupplies::release($member, consume: true);
    }

    /** 遠征行をロックした状態で、出発待ちの隊を往路へ進める。 */
    public function depart(HarvestExpedition $trip, CarbonInterface $when): void
    {
        $members = $trip->members;
        foreach ($members as $member) {
            if ($member->departed_at === null) {
                $this->startMember($member, $when);
            }
        }
        $party = ExpeditionRules::party($members);
        // 主催の移動にかかる秒数は募集時の見積もりを維持し、短縮できた待ち時間だけ到着を早める。
        $advance = $trip->next_at->getTimestamp() - $when->getTimestamp();
        $hostArrival = $trip->harvest_at?->subSeconds($advance)
            ?? $when->toImmutable()->addSeconds(ExpeditionRules::partySeconds($trip->route['out']['seconds'], $party));
        foreach ($members as $member) {
            if (! $member->arrives_at || ($member->host && $advance > 0)) {
                $member->update(['arrives_at' => $hostArrival, 'route' => $member->route ?? $trip->route]);
            }
        }
        $gatherAt = $members->max('arrives_at');
        $trip->update(['state' => 'outbound', 'departed_at' => $when, 'harvest_at' => $gatherAt, 'next_at' => $gatherAt,
            'return_at' => $gatherAt->addSeconds($trip->harvest_seconds + ExpeditionRules::partySeconds($trip->route['back'], $party))]);
    }

    private function scheduleReturns(HarvestExpedition $trip): void
    {
        $trip->harvest_seconds = $trip->members->min('stay_seconds') ?? $trip->harvest_seconds;
        $party = ExpeditionRules::party($trip->members);
        foreach ($trip->members as $member) {
            $route = $member->route ?? $trip->route;
            // 編成の速度は共有するが、復路の進入先と短縮率は各自の予約時点のものを使う。
            $route['back'] = ExpeditionRules::partyLeg($route['back'], $party);
            $member->update(['route' => $route, 'returns_at' => $trip->returnDepartureAt()->addSeconds($route['back']['seconds'])]);
            // 共通経路を参照する表示にも、主催者の確定した帰路と通過時刻を渡す。
            if ($member->host) {
                $trip->route = $route;
            }
        }
        $trip->return_at = $trip->members->max('returns_at');
        $trip->save();
    }

    private function arrive(HarvestExpedition $trip): void
    {
        $when = $trip->next_at;
        // 帰着時刻が異なる合同遠征でも、今回駐屯に戻った妖精の所有者だけをまとめて通知する。
        $arrived = [];
        foreach ($trip->members as $member) {
            if ($member->settled_at || ($member->returns_at && $member->returns_at->gt($when))) {
                continue;
            }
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
            $rewards = HarvestCollection::record($owner->id, $member->rewards);
            app(ExperienceService::class)->awardOnce($fairy, 'harvest_expedition', $member->id, $member->exp);
            // 旧駐屯地が廃村なら、帰着時点の所属村で通常どおり収穫物を荷下ろしする。
            if ($fairy->station_lost && $owner->village_id) {
                $fairy->village_id = $owner->village_id;
                $fairy->station_lost = false;
            }
            $bag = null;
            $unload = $owner->village_id === $fairy->village_id;
            if ($unload) {
                WarehouseStock::unload($owner->id, $fairy->id);
            } else {
                // EXPは別のモデルで付与されるため、レベルアップ後の上限で出発時と同じ判定を行う。
                $fairy->refresh();
                $bag = app(CharacterBag::class)->bagLoad($fairy, WeaponEffects::active($fairy));
            }
            $member->update(['settled_at' => $member->returns_at ?? $when, 'unloaded_at_return' => $unload, 'rewards' => $rewards]);
            Notification::recordHarvestReturn($trip, $member, $owner, $fairy, $bag);
            $fairy->stationed_at = $member->settled_at;
            Bosses\FairyHealth::resume($fairy, $member->settled_at->timestamp);
            $fairy->harvest_expedition_id = null;
            $fairy->save();
            $arrived[] = $owner->id;
        }
        ChatRoomsChanged::notify(...$arrived);
        $next = $trip->members()->whereNull('settled_at')->min('returns_at');
        $trip->update(['state' => $next ? 'returning' : 'done', 'next_at' => $next]);
    }
}

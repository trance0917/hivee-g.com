<?php

namespace App\Services;

use App\Events\ChatRoomsChanged;
use App\Models\Character;
use App\Models\HarvestExpedition;
use App\Models\HarvestExpeditionMember;
use App\Models\User;
use App\Models\Village;
use Illuminate\Support\Facades\DB;

final class ExpeditionBooking
{
    public function __construct(private VillageTravelRoutes $routes, private CharacterBag $bags, private ExpeditionClock $clock) {}

    /** 収穫地だけ通行不可でも端点に使える。逆向きの道が無ければ遠征できない。 */
    public function journeys(Village $target, array $origins, ?TravelBonuses $bonuses = null, bool $withRetrace = false, bool $withDistance = true): array
    {
        // 往復とも予約者の同じ補正で探索する。駐屯地内の収穫には進入するマスがない。
        // 収穫では直線距離で範囲も確認し、討伐では遠方でも通れる経路と実際の所要時間だけを求める。
        $out = $this->routes->toDestination($target->id, $origins, $target->id, bonuses: $bonuses, withRetrace: $withRetrace, withDistance: $withDistance);
        $returns = $this->routes->toDestination($target->id, array_keys($out), $target->id, returnFromDestination: true, bonuses: $bonuses);
        $pairs = [];
        foreach ($out as $origin => $leg) {
            if ($origin === $target->id) {
                $leg['seconds'] = (int) ceil(10 * $target->terrain->movement_cost);
                $back = $leg;
            } else {
                $back = $returns[$origin] ?? null;
            }
            if ($back) {
                $pairs[$origin] = ['out' => $leg, 'back' => $back];
            }
        }

        return $pairs;
    }

    public function book(User $actor, array $data, ?Village $target, ?int $join): int
    {
        return DB::transaction(function () use ($actor, $data, $target, $join) {
            $trip = $join ? HarvestExpedition::lockForUpdate()->findOrFail($join) : null;
            $owner = User::lockForUpdate()->findOrFail($actor->id);
            $fairy = $owner->characters()->lockForUpdate()->findOrFail($data['character_id']);
            // 旧テスト村を初期化した直後は、所属と駐屯先が決まるまで出発・合流させない。
            abort_unless($owner->village_id, 409, '先に所属村を選んでください。');
            $supplies = collect($data['supplies'] ?? [])->map(fn ($s) => [(int) $s['item_id'], (int) $s['quantity']])->sort()->values()->all();
            $fingerprint = hash('sha256', json_encode([$join, $target?->id, $fairy->id, $join ? null : $data['mode'],
                $join ? null : ($data['title'] ?? null), $join ? null : ($data['minutes'] ?? 5), $supplies], JSON_THROW_ON_ERROR));
            $receipt = HarvestExpeditionMember::where('reference', $data['reference'])->lockForUpdate()->first();
            if ($receipt) {
                abort_unless(hash_equals($receipt->fingerprint, $fingerprint) && $receipt->user_id === $owner->id && $receipt->character_id === $fairy->id
                    && ($join ? $receipt->expedition_id === $join && ! $receipt->host
                        : $receipt->host && $receipt->expedition->target_id === $target->id), 409);

                return $receipt->expedition_id;
            }
            abort_unless($fairy->specialty && $fairy->name && $fairy->village_id && ! $fairy->destination_village_id
                // 討伐中も村IDは出発地を指すため、別途派遣中かを確認する。
                && ! $fairy->boss_sortie_id && ! $fairy->harvest_expedition_id, 409, 'この妖精は出発できません。');
            $effects = WeaponEffects::active($fairy);
            // 合同でも参加者それぞれの所属村の精霊樹を参照する。
            $range = FairyRange::limit($fairy->level, $effects, true, $owner->village?->level ?? 0);
            abort_if($this->bags->bagLoad($fairy, $effects)['full'], 409, 'カバンがいっぱいです。');
            // 主催の往路は本人のみ。便乗する場合は、その時点の参加者に本人を足す。
            $candidate = ['level' => $fairy->level, 'specialty' => $fairy->specialty->value,
                'speed' => ExpeditionRules::speed($effects)];
            $now = now()->startOfSecond();
            $localDay = null;
            // 合同でも地形の効果は各自のもの。参加時に復路分も記録して編成確定まで保持する。
            $bonuses = TravelBonuses::forOwner($owner->id, $owner->village_id);
            if ($trip) {
                abort_unless($trip->mode === 'group' && in_array($trip->state, ['waiting','outbound'], true)
                    && $trip->harvest_at?->gt($now) && $trip->members->count() < HarvestExpedition::MAX_MEMBERS, 409, 'この募集には参加できません。');
                abort_if($trip->target_id === $fairy->village_id, 422, '駐屯地での収穫は単独のみです。');
                $route = $this->journeys($trip->target, [$fairy->village_id], $bonuses)[$fairy->village_id] ?? null;
                abort_unless($route, 422, '往復できる経路がありません。');
                // 便乗でも主催者のレベルや装備で本人の範囲を広げない。
                abort_if($route['out']['distance'] > $range, 422, '収穫できる範囲を超えています。');
                $party = ExpeditionRules::party($trip->members)->push($candidate);
                $route['out'] = ExpeditionRules::partyLeg($route['out'], $party);
                $arrival = $now->copy()->addSeconds($route['out']['seconds']);
                abort_if($arrival->gt($trip->harvest_at), 409, 'この妖精は主催の到着に間に合いません。');
            } else {
                $local = $fairy->village_id === $target->id;
                if ($local) {
                    abort_unless($data['mode'] === 'solo', 422, '駐屯地での収穫は単独のみです。');
                    $localDay = $now->copy()->timezone('Asia/Tokyo')->toDateString();
                    abort_if(HarvestExpeditionMember::where('character_id', $fairy->id)->where('local_day', $localDay)
                        ->where('cancelled', false)->count() >= 3, 422, '駐屯地での収穫は１日３回までです。');
                }
                abort_unless($target->terrain?->harvestSlots()->count() === 7, 422, 'このマスには収穫品が設定されていません。');
                $route = $this->journeys($target, [$fairy->village_id], $bonuses)[$fairy->village_id] ?? null;
                abort_unless($route, 422, '往復できる経路がありません。');
                abort_if($route['out']['distance'] > $range, 422, '収穫できる範囲を超えています。');
                $group = $data['mode'] === 'group';
                $departure = $group ? $now->copy()->addMinutes($data['minutes'] ?? 5)
                    : $now->copy()->addSeconds(config('harvest.solo_preparation_seconds'));
                $route['out'] = ExpeditionRules::partyLeg($route['out'], collect([$candidate]));
                $arrival = $departure->copy()->addSeconds($route['out']['seconds']);
                $trip = HarvestExpedition::create(['origin_id' => $fairy->village_id, 'target_id' => $target->id,
                    'mode' => $data['mode'], 'title' => $group ? ($data['title'] ?? null) : null, 'state' => 'waiting',
                    'route' => $route, 'harvest_seconds' => $target->terrain->harvest_seconds,
                    'next_at' => $departure, 'harvest_at' => $arrival]);
            }
            $member = $trip->members()->create(['route' => $route, 'arrives_at' => $arrival, 'stay_seconds' => $join ? $trip->target->terrain->harvest_seconds : $trip->harvest_seconds,
                'character_id' => $fairy->id, 'user_id' => $owner->id, 'reference' => $data['reference'],
                'fingerprint' => $fingerprint, 'host' => ! $join, 'local_day' => $localDay, 'level' => $fairy->level, 'specialty' => $fairy->specialty->value,
                'equipment' => $effects->map(fn ($e) => $e->only(['stat_code', 'operation', 'value']))->values()->all(),
                'supplies' => ExpeditionSupplies::reserve($owner->id, $data['supplies'] ?? [])]);
            $fairy->harvest_expedition_id = $trip->id;
            $fairy->save();
            if ($join) {
                $this->clock->startMember($member, $now);
                $trip->members->push($member);
                if ($trip->state === 'waiting' && $trip->members->count() === HarvestExpedition::MAX_MEMBERS) {
                    // 参加確定と主催の出発を同じ取引で行い、締切と重なったときは元の出発時刻を守る。
                    $this->clock->depart($trip, $trip->next_at->min($now));
                }
            }

            return $trip->id;
        }, 5);
    }

    public function updateSupplies(User $owner, int $id, int $fairy, array $items): void
    {
        DB::transaction(function () use ($owner, $id, $fairy, $items) {
            $trip = HarvestExpedition::lockForUpdate()->findOrFail($id);
            $member = $trip->members()->where('user_id', $owner->id)->where('character_id', $fairy)->firstOrFail();
            abort_unless($trip->state === 'waiting' && $trip->next_at->isFuture() && ! $trip->members()->whereNotNull('departed_at')->exists(), 409, 'すでに出発しました。');
            // 変更前の予約を解放し、新しい内容を同じ取引で検証する。失敗時は元の予約が残る。
            ExpeditionSupplies::release($member, false);
            $member->update(['supplies' => []]);
            $member->update(['supplies' => ExpeditionSupplies::reserve($owner->id, $items)]);
        }, 5);
    }

    public function leave(User $owner, int $id, int $fairy): void
    {
        DB::transaction(function () use ($owner, $id, $fairy) {
            $trip = HarvestExpedition::lockForUpdate()->findOrFail($id);
            $member = $trip->members()->where('character_id', $fairy)->where('user_id', $owner->id)->firstOrFail();
            abort_unless($trip->state === 'waiting' && $trip->next_at->isFuture() && ! $trip->members()->whereNotNull('departed_at')->exists(), 409, 'すでに出発しました。');
            foreach ($member->host ? $trip->members : [$member] as $m) {
                ExpeditionSupplies::release($m, false);
                // 予約中に駐屯地がなくなった場合は、出発を取り消した時点で所属村に戻す。
                $resident = User::withTrashed()->lockForUpdate()->findOrFail($m->user_id);
                $character = Character::lockForUpdate()->findOrFail($m->character_id);
                $character->harvest_expedition_id = null;
                if ($character->station_lost && $resident->village_id) {
                    VillageDisbandment::restation($character, $resident);
                    // 通常の予約取消では駐屯先が変わらない。廃村で再配置された場合だけ広場を更新する。
                    ChatRoomsChanged::notify($resident->id);
                } else {
                    $character->save();
                }
                $m->update(['cancelled' => true]);
            }
            if ($member->host) {
                $trip->update(['state' => 'cancelled', 'next_at' => null]);
            }
        }, 5);
    }
}

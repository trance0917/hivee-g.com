<?php

namespace App\Services;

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
    public function journeys(Village $target, array $origins): array
    {
        $out = $this->routes->toDestination($target->id, $origins, $target->id);
        $returns = $this->routes->toDestination($target->id, array_keys($out), $target->id, returnFromDestination: true);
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
                && ! $fairy->harvest_expedition_id, 409, 'この妖精は出発できません。');
            $effects = WeaponEffects::active($fairy);
            abort_if($this->bags->bagLoad($fairy, $effects)['full'], 409, 'カバンがいっぱいです。');
            $now = now()->startOfSecond();
            $localDay = null;
            if ($trip) {
                abort_unless($trip->mode === 'group' && $trip->state === 'waiting' && $trip->next_at->gt($now)
                    && $trip->origin_id === $fairy->village_id && $trip->members()->count() < 3, 409, 'この募集には参加できません。');
            } else {
                $local = $fairy->village_id === $target->id;
                if ($local) {
                    abort_unless($data['mode'] === 'solo', 422, '駐屯地での収穫は単独のみです。');
                    $localDay = $now->copy()->timezone('Asia/Tokyo')->toDateString();
                    abort_if(HarvestExpeditionMember::where('character_id', $fairy->id)->where('local_day', $localDay)
                        ->where('cancelled', false)->count() >= 3, 422, '駐屯地での収穫は１日３回までです。');
                }
                abort_unless($target->terrain?->harvestSlots()->count() === 7, 422, 'このマスには収穫品が設定されていません。');
                $route = $this->journeys($target, [$fairy->village_id])[$fairy->village_id] ?? null;
                abort_unless($route, 422, '往復できる経路がありません。');
                $group = $data['mode'] === 'group';
                $trip = HarvestExpedition::create(['origin_id' => $fairy->village_id, 'target_id' => $target->id,
                    'mode' => $data['mode'], 'title' => $group ? ($data['title'] ?? null) : null, 'state' => 'waiting',
                    'route' => $route, 'harvest_seconds' => $target->terrain->harvest_seconds,
                    'next_at' => $group ? $now->copy()->addMinutes($data['minutes'] ?? 5)
                        : $now->copy()->addSeconds(config('harvest.solo_preparation_seconds'))]);
            }
            $trip->members()->create(['character_id' => $fairy->id, 'user_id' => $owner->id, 'reference' => $data['reference'],
                'fingerprint' => $fingerprint, 'host' => ! $join, 'local_day' => $localDay, 'level' => $fairy->level, 'specialty' => $fairy->specialty->value,
                'equipment' => $effects->map(fn ($e) => $e->only(['stat_code', 'operation', 'value']))->values()->all(),
                'supplies' => ExpeditionSupplies::reserve($trip, $owner->id, $data['supplies'] ?? [])]);
            $fairy->harvest_expedition_id = $trip->id;
            $fairy->save();
            if ($join && $trip->members()->count() === 3) {
                $this->clock->depart($trip, $now);
            }

            return $trip->id;
        }, 5);
    }

    public function updateSupplies(User $owner, int $id, int $fairy, array $items): void
    {
        DB::transaction(function () use ($owner, $id, $fairy, $items) {
            $trip = HarvestExpedition::lockForUpdate()->findOrFail($id);
            $member = $trip->members()->where('user_id', $owner->id)->where('character_id', $fairy)->firstOrFail();
            abort_unless($trip->state === 'waiting' && $trip->next_at->isFuture(), 409, 'すでに出発しました。');
            // 変更前の予約を解放し、新しい内容を同じ取引で検証する。失敗時は元の予約が残る。
            ExpeditionSupplies::release($member, false);
            $member->update(['supplies' => []]);
            $member->update(['supplies' => ExpeditionSupplies::reserve($trip, $owner->id, $items)]);
        }, 5);
    }

    public function leave(User $owner, int $id, int $fairy): void
    {
        DB::transaction(function () use ($owner, $id, $fairy) {
            $trip = HarvestExpedition::lockForUpdate()->findOrFail($id);
            $member = $trip->members()->where('character_id', $fairy)->where('user_id', $owner->id)->firstOrFail();
            abort_unless($trip->state === 'waiting' && $trip->next_at->isFuture(), 409, 'すでに出発しました。');
            foreach ($member->host ? $trip->members : [$member] as $m) {
                ExpeditionSupplies::release($m, false);
                Character::whereKey($m->character_id)->update(['harvest_expedition_id' => null]);
                $m->update(['cancelled' => true]);
            }
            if ($member->host) {
                $trip->update(['state' => 'cancelled', 'next_at' => null]);
            }
        }, 5);
    }
}

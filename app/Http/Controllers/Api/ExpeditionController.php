<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HarvestExpedition;
use App\Models\HarvestExpeditionMember;
use App\Models\Item;
use App\Models\Village;
use App\Services\CharacterArrivals;
use App\Services\ExpeditionBooking;
use App\Services\ExpeditionClock;
use App\Services\CharacterBag;
use App\Services\ExpeditionRules;
use App\Services\ExpeditionSupplies;
use App\Services\WeaponEffects;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

final class ExpeditionController extends Controller
{
    private const RESULT_PAGE_SIZE = 20;
    private const TRIP_RELATIONS = ['origin.terrain', 'target.terrain', 'members.fairy:id,name', 'members.owner:id,name'];

    public function index(Request $request, ExpeditionClock $clock)
    {
        $clock->settle();
        $owner = $request->user();
        $origins = $owner->characters()->whereNotNull('specialty')->whereNull('destination_village_id')
            ->where(function ($q) {
                $q->whereNull('harvest_expedition_id')->orWhereIn('harvest_expedition_id',
                    HarvestExpedition::select('id')->where('state', 'waiting'));
            })->pluck('village_id');
        $own = fn ($q) => $q->where('user_id', $owner->id);
        $active = HarvestExpedition::whereIn('state', ['waiting', 'outbound', 'harvesting', 'returning'])
            ->where(fn ($q) => $q->whereHas('members', $own)->orWhere(fn ($q) => $q->where('state', 'waiting')
                ->where('mode', 'group')->whereIn('origin_id', $origins)))->pluck('id');
        $recent = $this->resultsFor($owner->id)->limit(self::RESULT_PAGE_SIZE + 1)->pluck('id');
        $trips = HarvestExpedition::whereIn('id', $active->merge($recent->take(self::RESULT_PAGE_SIZE)))
            ->with(self::TRIP_RELATIONS)->latest('id')->get();

        return ['now' => now()->toIso8601String(), 'unread_count' => $this->unreadCount($owner->id),
            'has_older_results' => $recent->count() > self::RESULT_PAGE_SIZE,
            'trips' => $this->descriptions($trips, $owner->id, $origins)];
    }

    private function resultsFor(int $owner)
    {
        return HarvestExpedition::where('state', 'done')->whereHas('members', fn ($m) => $m->where('user_id', $owner))
            ->orderByDesc('return_at')->orderByDesc('id');
    }

    private function unreadCount(int $owner): int
    {
        return HarvestExpeditionMember::where('user_id', $owner)->where('cancelled', false)->whereNull('result_read_at')
            ->whereHas('expedition', fn ($t) => $t->where('state', 'done'))->distinct()->count('expedition_id');
    }

    public function olderResults(Request $request)
    {
        $data = $request->validate(['before' => 'required|integer|min:1']);
        $owner = $request->user()->id;
        $before = $this->resultsFor($owner)->findOrFail($data['before']);
        $page = $this->resultsFor($owner)->where(fn ($q) => $q->where('return_at', '<', $before->return_at)
            ->orWhere(fn ($tie) => $tie->where('return_at', $before->return_at)->where('id', '<', $before->id)))
            ->with(self::TRIP_RELATIONS)->limit(self::RESULT_PAGE_SIZE + 1)->get();

        return ['has_more' => $page->count() > self::RESULT_PAGE_SIZE,
            'trips' => $this->descriptions($page->take(self::RESULT_PAGE_SIZE), $owner, collect())];
    }

    public function readResult(Request $request, int $id)
    {
        $owner = $request->user()->id;
        $trip = $this->resultsFor($owner)->findOrFail($id);
        // 同じ所有者が複数体出しても手帳には一件。再送しても最初の既読日時を保持する。
        $trip->members()->where('user_id', $owner)->whereNull('result_read_at')->update(['result_read_at' => now()]);

        return ['unread_count' => $this->unreadCount($owner)];
    }

    private function descriptions(Collection $trips, int $owner, Collection $origins): Collection
    {
        // 予約時の効果と数量を保ち、過去の持ち込み品にも現在の品目マスタの色を使う。
        $ids = $trips->flatMap(fn ($trip) => $trip->members->flatMap(fn ($member) => array_column($member->supplies ?? [], 'item_id')))->unique();
        $grades = $ids->isEmpty() ? collect() : Item::whereIntegerInRaw('id', $ids)->pluck('rarity', 'id');

        return $trips->map(fn ($trip) => $this->describe($trip, $owner, $origins->contains($trip->origin_id), $grades))->values();
    }

    private function describe(HarvestExpedition $t, int $ownerId, bool $canRecruit, Collection $grades): array
    {
        return [
            'id' => $t->id, 'title' => $t->title, 'state' => $t->state, 'mode' => $t->mode,
            'origin' => $t->origin->hex_id, 'target' => $t->target->hex_id, 'destination' => $t->target->display_name,
            'recruiting' => $t->state === 'waiting' && $t->mode === 'group' && $canRecruit,
            'next_at' => $t->next_at, 'departed_at' => $t->departed_at, 'harvest_at' => $t->harvest_at, 'return_at' => $t->return_at,
            'harvest_seconds' => $t->harvest_seconds, 'return_departure_at' => $t->returnDepartureAt(),
            'unread' => $t->state === 'done' && $t->members->contains(fn ($m) => $m->user_id === $ownerId && $m->result_read_at === null),
            'route' => in_array($t->state, ['outbound', 'returning']) ? $t->route : null,
            'members' => $t->members->map(fn ($m) => ['id' => $m->character_id, 'name' => $m->fairy->name, 'owner' => $m->owner->name,
                'mine' => $m->user_id === $ownerId, 'host' => $m->host, 'level' => $m->level, 'specialty' => $m->specialty,
                'supplies' => array_map(fn ($s) => array_merge($s, ['rarity' => $grades->get($s['item_id'], 'normal')]), $m->supplies ?? [])] + ($m->user_id === $ownerId && $t->state === 'done'
                    ? ['rewards' => $m->rewards, 'exp' => $m->exp] : [])),
        ];
    }

    public function options(Request $request, Village $village, ExpeditionClock $clock, ExpeditionBooking $booking, CharacterBag $bags)
    {
        $clock->settle();
        $owner = $request->user();
        CharacterArrivals::settle($owner->id);
        $fairies = $owner->characters()->whereNotNull('specialty')->whereNull('destination_village_id')
            ->with('stayVillage:id,hex_id')->orderBy('id')->get();
        $group = null;
        if ($request->filled('join')) {
            $group = HarvestExpedition::whereKey($request->integer('join'))->where('mode', 'group')->where('state', 'waiting')
                ->where('target_id', $village->id)->whereIn('origin_id', $owner->characters()->whereNull('destination_village_id')->pluck('village_id'))
                ->firstOrFail();
            $fairies = $fairies->where('village_id', $group->origin_id);
        }
        // 遠征中の妖精は一覧に残す。選べない妖精の経路・装備効果は計算しない。
        [$busy, $fairies] = $fairies->partition(fn ($fairy) => $fairy->harvest_expedition_id !== null);
        $otherMembers = $group ? $group->members->map(fn ($m) => ['level' => $m->level, 'specialty' => $m->specialty,
            'speed' => ExpeditionRules::speed(collect($m->equipment))]) : collect();
        $routes = $group ? [$group->origin_id => $group->route] : ($village->terrain?->harvestSlots()->count() === 7 ? $booking->journeys($village, $fairies->pluck('village_id')->unique()->all()) : []);
        $options = [];
        $fullFairies = [];
        foreach ($fairies as $fairy) {
            $legs = $routes[$fairy->village_id] ?? null;
            if (! $legs) {
                continue;
            }
            $candidate = ['id' => $fairy->id, 'name' => $fairy->name, 'level' => $fairy->level,
                'specialty' => $fairy->specialty->value, 'origin' => $fairy->stayVillage->hex_id,
                'steps' => $legs['out']['steps']];
            $effects = WeaponEffects::active($fairy);
            $bag = $bags->bagLoad($fairy, $effects);
            if ($bag['full']) {
                $fullFairies[] = $candidate + ['bag' => ['weight' => $bag['weight'], 'capacity' => $bag['capacity']]];
                continue;
            }
            $party = $otherMembers->concat([['level' => $fairy->level, 'specialty' => $fairy->specialty->value, 'speed' => ExpeditionRules::speed($effects)]]);
            $seconds = fn ($leg) => ExpeditionRules::partySeconds($legs[$leg]['seconds'], $party);
            $options[] = $candidate + ['out' => $seconds('out'), 'back' => $seconds('back')];
        }

        return ['destination' => $village->display_name, 'fairies' => collect($options)->sortBy('steps')->values(),
            'full_fairies' => $fullFairies,
            'busy_fairies' => $busy->values()->map(fn ($fairy) => ['id' => $fairy->id, 'name' => $fairy->name,
                'specialty' => $fairy->specialty->value, 'level' => $fairy->level]),
            'solo_preparation_seconds' => config('harvest.solo_preparation_seconds'),
            'harvest_seconds' => $group ? $group->harvest_seconds : $village->terrain?->harvest_seconds,
            'inventory' => ExpeditionSupplies::inventory($owner->id)];
    }

    /** 募集が一覧から消えた時だけ、出発と解散を区別する。獲得品や参加者情報は返さない。 */
    public function state(Request $request, int $id, ExpeditionClock $clock)
    {
        $clock->settle();
        $owner = $request->user();
        $trip = HarvestExpedition::whereKey($id)->where(function ($q) use ($owner) {
            $q->whereIn('id', HarvestExpeditionMember::select('expedition_id')->where('user_id', $owner->id))
                ->orWhere(fn ($group) => $group->where('mode', 'group')
                    ->whereIn('origin_id', $owner->characters()->whereNull('destination_village_id')->select('village_id')));
        })->firstOrFail(['state']);

        return ['state' => $trip->state];
    }

    private function input(Request $r, bool $create): array
    {
        return $r->validate(['reference' => 'required|uuid', 'character_id' => 'required|integer|min:1',
            'supplies' => 'sometimes|array|list|max:4', 'supplies.*.item_id' => 'required|integer|distinct|min:1',
            'supplies.*.quantity' => 'required|integer|between:1,3'] + ($create
                ? ['mode' => 'required|in:solo,group', 'title' => 'nullable|string|max:30', 'minutes' => 'sometimes|integer|in:3,5,10,15,30'] : []));
    }

    public function create(Request $r, Village $village, ExpeditionBooking $booking, ExpeditionClock $clock)
    {
        $clock->settle();
        CharacterArrivals::settle($r->user()->id);

        return ['id' => $booking->book($r->user(), $this->input($r, true), $village, null)];
    }

    public function join(Request $r, int $id, ExpeditionBooking $booking, ExpeditionClock $clock)
    {
        $clock->settle();
        CharacterArrivals::settle($r->user()->id);

        return ['id' => $booking->book($r->user(), $this->input($r, false), null, $id)];
    }

    public function update(Request $r, int $id, int $fairy, ExpeditionBooking $booking)
    {
        $data = $r->validate(['supplies' => 'present|array|list|max:4', 'supplies.*.item_id' => 'required|integer|min:1|distinct',
            'supplies.*.quantity' => 'required|integer|between:1,3']);
        $booking->updateSupplies($r->user(), $id, $fairy, $data['supplies']);

        return response()->noContent();
    }

    public function leave(Request $r, int $id, int $fairy, ExpeditionBooking $booking)
    {
        $booking->leave($r->user(), $id, $fairy);

        return response()->noContent();
    }
}

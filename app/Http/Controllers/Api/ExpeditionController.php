<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HarvestExpedition;
use App\Models\Village;
use App\Services\CharacterArrivals;
use App\Services\ExpeditionBooking;
use App\Services\ExpeditionClock;
use App\Services\ExpeditionHarvest;
use App\Services\ExpeditionRules;
use App\Services\ExpeditionSupplies;
use App\Services\WeaponEffects;
use Illuminate\Http\Request;

final class ExpeditionController extends Controller
{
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
        $active = HarvestExpedition::whereIn('state', ['waiting', 'outbound', 'returning'])
            ->where(fn ($q) => $q->whereHas('members', $own)->orWhere(fn ($q) => $q->where('state', 'waiting')
                ->where('mode', 'group')->whereIn('origin_id', $origins)))->pluck('id');
        $recent = HarvestExpedition::where('state', 'done')->whereHas('members', $own)->latest('return_at')->limit(20)->pluck('id');
        $trips = HarvestExpedition::whereIn('id', $active->merge($recent))->with(['origin.terrain', 'target.terrain',
            'members.fairy:id,name', 'members.owner:id,name'])->latest('id')->get();

        return ['now' => now()->toIso8601String(), 'trips' => $trips->map(fn ($t) => [
            'id' => $t->id, 'title' => $t->title, 'state' => $t->state, 'mode' => $t->mode,
            'origin' => $t->origin->hex_id, 'target' => $t->target->hex_id, 'destination' => $t->target->display_name,
            'recruiting' => $t->state === 'waiting' && $t->mode === 'group' && $origins->contains($t->origin_id),
            'next_at' => $t->next_at, 'departed_at' => $t->departed_at, 'harvest_at' => $t->harvest_at, 'return_at' => $t->return_at,
            'route' => in_array($t->state, ['outbound', 'returning']) ? $t->route : null,
            'members' => $t->members->map(fn ($m) => ['id' => $m->character_id, 'name' => $m->fairy->name, 'owner' => $m->owner->name,
                'mine' => $m->user_id === $owner->id, 'host' => $m->host, 'level' => $m->level, 'specialty' => $m->specialty,
                'supplies' => $m->supplies] + ($m->user_id === $owner->id && $t->state === 'done'
                    ? ['rewards' => $m->rewards, 'exp' => $m->exp] : [])),
        ])];
    }

    public function options(Request $request, Village $village, ExpeditionClock $clock, ExpeditionBooking $booking, ExpeditionHarvest $harvest)
    {
        $clock->settle();
        $owner = $request->user();
        CharacterArrivals::settle($owner->id);
        $fairies = $owner->characters()->whereNotNull('specialty')->whereNull('destination_village_id')
            ->whereNull('harvest_expedition_id')->with('stayVillage.terrain')->orderBy('id')->get();
        $group = null;
        if ($request->filled('join')) {
            $group = HarvestExpedition::whereKey($request->integer('join'))->where('mode', 'group')->where('state', 'waiting')
                ->where('target_id', $village->id)->whereIn('origin_id', $owner->characters()->whereNull('destination_village_id')->pluck('village_id'))
                ->firstOrFail();
            $fairies = $fairies->where('village_id', $group->origin_id);
        }
        $otherMembers = $group ? $group->members->map(fn ($m) => ['level' => $m->level, 'specialty' => $m->specialty,
            'speed' => ExpeditionRules::speed(collect($m->equipment))]) : collect();
        $routes = $group ? [$group->origin_id => $group->route] : ($village->terrain?->harvestSlots()->count() === 7 ? $booking->journeys($village, $fairies->pluck('village_id')->unique()->all()) : []);
        $options = [];
        foreach ($fairies as $fairy) {
            $legs = $routes[$fairy->village_id] ?? null;
            $effects = WeaponEffects::active($fairy);
            if (! $legs || $harvest->full($fairy, $effects)) {
                continue;
            }
            $party = $otherMembers->concat([['level' => $fairy->level, 'specialty' => $fairy->specialty->value, 'speed' => ExpeditionRules::speed($effects)]]);
            $seconds = fn ($leg) => ExpeditionRules::partySeconds($legs[$leg]['seconds'], $party);
            $options[] = ['id' => $fairy->id, 'name' => $fairy->name, 'level' => $fairy->level, 'specialty' => $fairy->specialty->value,
                'origin' => $fairy->stayVillage->hex_id, 'station' => $fairy->stayVillage->display_name,
                'steps' => $legs['out']['steps'], 'out' => $seconds('out'), 'back' => $seconds('back')];
        }

        return ['destination' => $village->display_name, 'fairies' => collect($options)->sortBy('steps')->values(),
            'inventory' => ExpeditionSupplies::inventory($owner->id)];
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

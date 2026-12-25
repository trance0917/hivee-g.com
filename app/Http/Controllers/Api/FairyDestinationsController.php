<?php

namespace App\Http\Controllers\Api;

use App\Models\HarvestExpeditionMember;
use App\Services\CharacterArrivals;
use App\Services\CharacterBag;
use App\Services\ExpeditionClock;
use App\Services\FairyRange;
use App\Services\VillageTravelRoutes;
use App\Services\WeaponEffects;
use Illuminate\Http\Request;

final class FairyDestinationsController
{
    public function __invoke(Request $request, int $character, ExpeditionClock $clock, CharacterBag $bags, VillageTravelRoutes $routes): array
    {
        $mode = $request->validate(['mode' => 'required|in:harvest,station'])['mode'];
        $clock->settle();
        CharacterArrivals::settle($request->user()->id);
        $fairy = $request->user()->characters()->with('stayVillage:id,hex_id')->findOrFail($character);
        // 討伐参加中は行き先を変更できない。
        abort_unless(!$fairy->boss_sortie_id && $fairy->specialty && $fairy->stayVillage && !$fairy->destination_village_id && !$fairy->harvest_expedition_id, 409, 'この妖精は現在出発できません。');
        $harvest = $mode === 'harvest';
        // 地図で選べる範囲も確定時と同じ装備込みの上限で絞る。
        $effects = WeaponEffects::active($fairy);
        $home = $request->user()->village;
        $range = FairyRange::limit($fairy->level, $effects, $harvest, $home?->level ?? 0);
        $local = false;
        if ($harvest) {
            abort_if($bags->bagLoad($fairy, $effects)['full'], 409, 'バッグがいっぱいです。');
            $local = HarvestExpeditionMember::where('character_id', $fairy->id)
                ->where('local_day', now('Asia/Tokyo')->toDateString())->where('cancelled', false)->count() < 3;
        }
        return ['range' => $range, 'hexes' => $routes->destinations($fairy->stayVillage->hex_id, $harvest, $local,
            $range, $harvest ? null : $home?->hex_id)];
    }
}

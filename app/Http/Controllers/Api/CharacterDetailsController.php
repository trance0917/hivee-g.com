<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CharacterArrivals;
use App\Services\CharacterBag;
use App\Services\WeaponEffects;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CharacterDetailsController extends Controller
{
    public function __invoke(Request $request, int $character, CharacterBag $bag): array
    {
        $owner = $request->user();
        CharacterArrivals::settle($owner->id);

        return DB::transaction(function () use ($owner, $character, $bag) {
            $fairy = $owner->characters()->whereNotNull('specialty')
                ->with(['stayVillage.terrain', 'destinationVillage.terrain'])->findOrFail($character);

            return [
                'id' => $fairy->id, 'name' => $fairy->name, 'specialty' => $fairy->specialty->value,
                'level' => $fairy->level, 'exp_progress_percent' => $fairy->exp_progress_percent,
                'garrison' => $fairy->stayVillage?->display_name, 'moving_to' => $fairy->destinationVillage?->display_name,
                'expedition_id' => $fairy->harvest_expedition_id,
                'bag' => $bag->bagLoad($fairy, WeaponEffects::active($fairy)) + ['items' => $bag->contents($fairy)],
            ];
        });
    }
}

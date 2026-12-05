<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CharacterArrivals;
use App\Services\CharacterWeapons;
use App\Services\WarehouseCrafting;
use Illuminate\Http\Request;

class CharacterWeaponController extends Controller
{
    public function show(Request $request, int $character, CharacterWeapons $weapons, WarehouseCrafting $crafting)
    {
        $owner = $request->user();
        CharacterArrivals::settle($owner->id);
        return response()->json($weapons->options($owner, $owner->characters()->findOrFail($character), $crafting));
    }

    public function update(Request $request, int $character, CharacterWeapons $weapons)
    {
        $input = $request->validate(['previous_item_id' => ['present', 'nullable', 'integer', 'min:1'],
            'item_id' => ['present', 'nullable', 'integer', 'min:1']]);
        $owner = $request->user();
        CharacterArrivals::settle($owner->id);
        $weapons->change($owner->id, $character, $input['previous_item_id'], $input['item_id']);
        return response()->noContent();
    }

    public function unload(Request $request, int $character, CharacterWeapons $weapons)
    {
        $owner = $request->user();
        CharacterArrivals::settle($owner->id);
        $weapons->unload($owner->id, $character);
        return response()->noContent();
    }

    public function craft(Request $request, WarehouseCrafting $crafting)
    {
        $input = $request->validate(['recipe_id' => ['required', 'integer', 'min:1'], 'reference' => ['required', 'uuid']]);
        $crafting->craft($request->user()->id, $input['recipe_id'], $input['reference']);
        return response()->noContent();
    }
}

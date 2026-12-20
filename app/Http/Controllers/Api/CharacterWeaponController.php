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
            'item_id' => ['present', 'nullable', 'integer', 'min:1'],
            'previous_instance_id' => ['nullable', 'integer', 'min:1'], 'instance_id' => ['nullable', 'integer', 'min:1']]);
        $exact = array_key_exists('instance_id', $input) || array_key_exists('previous_instance_id', $input);
        if ($exact) {
            abort_unless(array_key_exists('instance_id', $input) && array_key_exists('previous_instance_id', $input)
                && ($input['item_id'] === null) === ($input['instance_id'] === null)
                && ($input['previous_item_id'] === null) === ($input['previous_instance_id'] === null), 422, '武器を選び直してください。');
        }
        $owner = $request->user();
        CharacterArrivals::settle($owner->id);
        $weapons->change($owner->id, $character, $input['previous_item_id'], $input['item_id'],
            $input['previous_instance_id'] ?? null, $input['instance_id'] ?? null, $exact);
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
        // 討伐工房は表示した必要数も照合する。
        $input = $request->validate(['recipe_id' => ['required', 'integer', 'min:1'], 'reference' => ['required', 'uuid'],
            'expected_cost' => ['sometimes', 'integer', 'min:1']]);
        $crafting->craft($request->user()->id, $input['recipe_id'], $input['reference'], $input['expected_cost'] ?? null);
        return response()->noContent();
    }
}

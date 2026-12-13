<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\UserInventory;
use Illuminate\Http\Request;

class InventoryController extends Controller
{
    public function show(Request $request, UserInventory $inventory)
    {
        return response()->json($inventory->contents($request->user()->id, $request->boolean('usage_only')));
    }

    public function discard(Request $request, UserInventory $inventory)
    {
        $input = $request->validate([
            'item_id' => ['required', 'integer', 'min:1'],
            'instance_id' => ['nullable', 'integer', 'min:1'],
            'quantity' => ['required', 'integer', 'min:1'],
            'reference' => ['required', 'uuid'],
        ]);
        $owner = $request->user()->id;
        $inventory->discard($owner, $input['item_id'], $input['instance_id'] ?? null, $input['quantity'], $input['reference']);

        return response()->json($inventory->contents($owner));
    }

    public function useItem(Request $request, UserInventory $inventory)
    {
        $input = $request->validate([
            'item_id' => ['required', 'integer', 'min:1'], 'reference' => ['required', 'uuid'],
            'expected_effect' => ['sometimes', 'array:amount,seconds,code,transfer', 'required_array_keys:amount,seconds'],
            'expected_effect.code' => ['sometimes', 'in:village_transfer_reset,warehouse_capacity'],
            'expected_effect.transfer' => ['sometimes', 'nullable', 'uuid'],
            'expected_effect.amount' => ['required_with:expected_effect', 'integer', 'min:1'],
            'expected_effect.seconds' => ['nullable', 'integer', 'min:1'],
        ]);
        $owner = $request->user()->id;
        $inventory->useItem($owner, $input['item_id'], $input['reference'], $input['expected_effect'] ?? null);
        return response()->json($inventory->contents($owner));
    }
}

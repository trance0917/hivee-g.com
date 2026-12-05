<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CharacterArrivals;
use App\Services\CharacterHarvest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CharacterHarvestController extends Controller
{
    /** 到着済みの妖精を反映し、本人のカバンと現在地で使える鈴を返す。 */
    public function show(Request $request, int $character, CharacterHarvest $harvest): JsonResponse
    {
        $owner = $request->user();
        CharacterArrivals::settle($owner->id);
        $fairy = $owner->characters()->findOrFail($character);

        return response()->json($harvest->options($owner, $fairy))->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, int $character, CharacterHarvest $harvest): JsonResponse
    {
        // クライアントから個数・地形・抽選結果を受け取らず、表示した村と収穫番号を照合する。
        $input = $request->validate([
            'village_id' => ['required', 'integer', 'min:1'],
            'sequence' => ['required', 'integer', 'min:1'],
            'bell_code' => ['present', 'nullable', 'string', 'max:64'],
        ]);
        $owner = $request->user();
        CharacterArrivals::settle($owner->id);
        $rewards = $harvest->collect($owner->id, $character, (int) $input['village_id'],
            (int) $input['sequence'], $input['bell_code']);
        $state = $harvest->options($owner->fresh(), $owner->characters()->findOrFail($character));

        return response()->json(['rewards' => $rewards, 'state' => $state])->header('Cache-Control', 'private, no-store');
    }
}

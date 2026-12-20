<?php

namespace App\Http\Controllers\Api;

use App\Services\AdventureRewards;
use App\Services\WarehouseCrafting;
use Illuminate\Http\Request;

final class AdventureController
{
    // ガイドを開いたときだけ進捗と手持ち素材を取得する。
    public function show(Request $request, AdventureRewards $rewards, WarehouseCrafting $craft)
    {
        $player = $request->user();

        return $rewards->progress($player) + ['recipes' => $craft->recipes($player->id, true)];
    }

    public function claim(Request $request, AdventureRewards $rewards)
    {
        $data = $request->validate(['key' => 'required|string|max:80']);
        $rewards->receive($request->user()->id, $data['key']);

        return response()->noContent();
    }
}

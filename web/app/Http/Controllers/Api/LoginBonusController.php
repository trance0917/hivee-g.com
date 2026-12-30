<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LoginBonus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class LoginBonusController extends Controller
{
    /** トップとワールドの両方から呼ばれても、この時点では倉庫に付与しない。 */
    public function show(Request $request, LoginBonus $bonus): JsonResponse
    {
        return response()->json($bonus->status($request->user()->id));
    }

    public function claim(Request $request, LoginBonus $bonus): JsonResponse
    {
        // 所有者・通算日数・選択数・付与数量はサーバー側の値だけを使う。
        $selection = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'offer_token' => ['required', 'string', 'size:64'],
            'item_ids' => ['required', 'array', 'list', 'min:1', 'max:'.LoginBonus::MAX_SELECT],
            'item_ids.*' => ['required', 'integer:strict', 'min:1', 'distinct:strict'],
        ]);

        return response()->json($bonus->claim($request->user()->id, $selection));
    }
}

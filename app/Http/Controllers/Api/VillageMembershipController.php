<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Village;
use App\Services\CharacterArrivals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VillageMembershipController extends Controller
{
    public function show(Request $request, Village $village): JsonResponse
    {
        CharacterArrivals::settle(destinationVillageId: $village->id);
        $village->loadCount(['residents', 'stationedCharacters']);
        // 名前のない村だけ、地形マスタから表示名を取得する。
        $details = [
            'id' => $village->id,
            'name' => $village->display_name,
            'can_join' => $village->allowsInitialMembership(),
            'residents_count' => $village->residents_count,
            'stationed_characters_count' => $village->stationed_characters_count,
            'level' => $village->level,
        ];

        // ワールドの村情報を開いたときだけ収穫枠を読む。初回入村の確認画面でもこのAPIを使う。
        if ($request->boolean('with_harvest_items')) {
            $terrainItems = $village->terrain?->harvestItemPreviews() ?? collect();
            $details['harvest_items'] = $terrainItems->concat($village->specialDropItemPreviews());
        }

        if ($request->boolean('with_stationed_preview')) {
            $details['stationed_preview'] = $village->stationedCharacters()
                ->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [$request->user()->id])
                ->orderByRaw('CASE WHEN stationed_at IS NULL THEN 1 ELSE 0 END')
                ->orderBy('stationed_at')->orderBy('id')->limit(10)->get(['id', 'name', 'specialty']);
        }

        return response()->json($details)->header('Cache-Control', 'private, no-store');
    }

    public function join(Request $request, Village $village, InitialDataController $initialData): JsonResponse
    {
        DB::transaction(function () use ($request, $village): void {
            // 初回入村専用。二つのタブから別々の村を選んでも、先に確定した所属を守る。
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            if ($user->village_id === $village->id) {
                return; // 同じ村への再送は成功として扱う。
            }
            abort_if($user->village_id !== null, 409, 'すでに別の村に所属しています。');

            // 確認画面を開いた後の変更も反映し、保存完了まで地形と村の対応を保つ。
            $village = Village::query()->with(['terrain' => fn ($query) => $query->sharedLock()])
                ->sharedLock()->findOrFail($village->id);
            abort_unless($village->allowsInitialMembership(), 422, 'この村は入村できません');

            $user->village()->associate($village);
            // 初回の所属確定と同時に記録する。同じ村への再送は上で処理済み。
            $user->village_joined_at = now();
            $user->save();
        });

        // 最新の所属と所有妖精をまとめて返し、画面側で次の手順を判定する。
        return $initialData($request);
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Village;
use App\Models\VillageNeighbor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class VillageController extends Controller
{
    /**
     * 共通の取得ロジック
     */
    private function getRegisteredVillagesResponse(?Builder $query = null)
    {
        return ($query ?? Village::query())
            ->with(['terrain:code,name,color,can_pass,is_developable']) // 地形名・色と村設定の既定値を取得
            ->select(['id', 'hex_id', 'terrain_code', 'name', 'can_pass', 'is_developable', 'level'])
            // ワールドの範囲取得では品目の有無だけを返す。明細は村を開いたときに取得する。
            ->when($query !== null, fn (Builder $villages) => $villages->withExists('availableSpecialDropItems as has_village_items'))
//            ->where('prefecture_id', 28)
            ->get()
            ->map(function ($village) {
                return [
                    'hex_id' => $village->hex_id,
                    'terrain_code' => $village->terrain_code,
                    'terrain_name' => $village->terrain?->name,
                    'terrain_color' => $village->terrain?->color,
                    'name' => $village->name ?? '',
                    'can_pass' => $village->can_pass,
                    'is_developable' => $village->hasSpiritTree(),
                    'level' => $village->level,
                    ...($village->has_village_items === null ? [] : ['has_village_items' => (bool) $village->has_village_items]),
                ];
            });
    }

    /**
     * Handle the incoming request.
     */
    public function getRegistedVillages(Request $request)
    {
        return response()->json($this->getRegisteredVillagesResponse());
    }

    public function getVisibleVillages(Request $request)
    {
        $bounds = $request->validate([
            'south' => ['required', 'numeric', 'between:-90,90'],
            'north' => ['required', 'numeric', 'between:-90,90', 'gt:south'],
            'west' => ['required', 'numeric', 'between:-180,180'],
            'east' => ['required', 'numeric', 'between:-180,180'],
        ]);
        $south = (float) $bounds['south'];
        $north = (float) $bounds['north'];
        $west = (float) $bounds['west'];
        $east = (float) $bounds['east'];

        $query = Village::query()->whereBetween('latitude', [$south, $north]);
        if ($west <= $east) {
            $query->whereBetween('longitude', [$west, $east]);
        } else {
            // 日付変更線をまたぐ範囲は、東経側と西経側の両方を取得する。
            $query->where(fn (Builder $query) => $query
                ->where('longitude', '>=', $west)
                ->orWhere('longitude', '<=', $east));
        }

        return response()->json($this->getRegisteredVillagesResponse($query));
    }

    public function saveVillages(Request $request)
    {
        $validated = $request->validate([
            'mode' => ['required', 'string', Rule::in(['save', 'delete'])],
            'prefecture_id' => ['required', 'integer', 'exists:prefectures,id'],
            'terrain_code' => ['required', 'string', 'exists:terrains,code'],
            'villages' => ['required', 'array', 'min:1'],
            'villages.*.hex_id' => ['required', 'string', 'max:32'],
            'villages.*.latitude' => ['required', 'numeric'],
            'villages.*.longitude' => ['required', 'numeric'],
            'neighbors' => ['nullable', 'array'],
            'neighbors.*' => ['array', 'list', 'size:2'],
            'neighbors.*.*' => ['required', 'string', 'max:32'],
        ]);

        $mode = $validated['mode'];
        $hexIds = collect($validated['villages'])->pluck('hex_id');
        // ★ 渡ってきた引数ごとに処理を分ける
        if ($mode === 'delete') {
            DB::transaction(function () use ($hexIds) {
                // VillageNeighbor モデルを使って関連する隣接レコードを削除
                VillageNeighbor::whereIn('hex_id', $hexIds)
                    ->orWhereIn('neighbor_hex_id', $hexIds)
                    ->delete();

                // マス本体の削除
                Village::whereIn('hex_id', $hexIds)->delete();
            });

            return response()->json($this->getRegisteredVillagesResponse());
        }

        $prefId = $validated['prefecture_id'];
        $terrainCode = $validated['terrain_code'];

        // 一括登録用の配列を整形
        $insertData = collect($validated['villages'])->map(function ($village) use ($prefId, $terrainCode) {
            return [
                'prefecture_id' => $prefId,
                'terrain_code' => $terrainCode,
                'hex_id' => $village['hex_id'],
                'latitude' => $village['latitude'],
                'longitude' => $village['longitude'],
            ];
        })->toArray();

        DB::transaction(function () use ($insertData, $validated, $hexIds) {
            // 重複した hex_id は更新し、マスと隣接関係を同じトランザクションで保存する。
            Village::upsert($insertData, ['hex_id']);

            // 隣接関係の登録
            $neighbors = $validated['neighbors'] ?? [];
            if (! empty($neighbors)) {
                // 候補相手（第2要素）を集める
                $candidateOppositeIds = collect($neighbors)->pluck(1)->unique();

                // 相手マスが実際にDBに存在するかチェック
                $existingHexIds = Village::whereIn('hex_id', $candidateOppositeIds)
                    ->pluck('hex_id')
                    ->flip();

                // 実在するペアのみ抽出
                $neighborInserts = [];
                foreach ($neighbors as [$fromHex, $toHex]) {
                    if ($fromHex !== $toHex && $hexIds->containsStrict($fromHex) && isset($existingHexIds[$toHex])) {
                        $neighborInserts[] = [
                            'hex_id' => $fromHex,
                            'neighbor_hex_id' => $toHex,
                        ];
                        $neighborInserts[] = [
                            'hex_id' => $toHex,
                            'neighbor_hex_id' => $fromHex,
                        ];
                    }
                }

                if (! empty($neighborInserts)) {
                    // ★ VillageNeighbor モデル経由で insertOrIgnore
                    VillageNeighbor::insertOrIgnore($neighborInserts);
                }
            }
        });

        return response()->json($this->getRegisteredVillagesResponse());
    }
}

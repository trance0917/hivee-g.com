<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Terrain;
use App\Models\Village;
use App\Models\VillageNeighbor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class VillageController extends Controller
{
    // 村詳細の人数と同じ範囲で判定する。別の村に所属する妖精の駐屯も対象。
    private const OCCUPANCY = ['residents', 'stationedCharacters'];

    /**
     * 共通の取得ロジック
     */
    private function getRegisteredVillagesResponse(?Builder $query = null, bool $settings = false)
    {
        return ($query ?? Village::query())
            ->with(['terrain:code,name,color,can_pass,is_developable']) // 地形名・色と村設定の既定値を取得
            ->select(['id', 'hex_id', 'terrain_code', 'name', 'can_pass', 'is_developable', 'level'])
            // 管理用の一覧でだけ、各村の在籍・駐屯の有無をまとめて取得する。
            ->when($settings, fn (Builder $villages) => $villages->withExists(self::OCCUPANCY))
            // ワールドの範囲取得では品目の有無だけを返す。明細は村を開いたときに取得する。
            ->when($query !== null, fn (Builder $villages) => $villages->addSelect('flag_filename')
                ->withExists('availableSpecialDropItems as has_village_items'))
//            ->where('prefecture_id', 28)
            ->get()
            ->map(function ($village) use ($settings) {
                return [
                    'hex_id' => $village->hex_id,
                    'terrain_code' => $village->terrain_code,
                    'terrain_name' => $village->terrain?->name,
                    'terrain_color' => $village->terrain?->color,
                    'name' => $village->name ?? '',
                    'can_pass' => $village->can_pass,
                    'is_developable' => $village->hasSpiritTree(),
                    ...($settings ? $this->developabilitySettings($village) : []),
                    'level' => $village->level,
                    ...($village->flag_filename ? ['flag_url' => $village->flagUrl()] : []),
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

    // ゲーム側には実効値だけを渡し、管理画面では地形の既定値と村の保存値も区別する。
    private function developabilitySettings(Village $village): array
    {
        $raw = $village->getRawOriginal('is_developable');

        return [
            'terrain_is_developable' => $village->terrain?->is_developable,
            'is_developable_override' => $raw === null ? null : (bool) $raw,
            'disable_reason' => $this->disableReason($village),
        ];
    }

    // 操作前の案内と、一覧取得後に村人や妖精が増えた場合のエラーを揃える。
    private function disableReason(Village $village): ?string
    {
        return match (true) {
            $village->residents_exists && $village->stationed_characters_exists => '村人と駐屯中の妖精がいるため、入村不可にできません。',
            (bool) $village->residents_exists => '村人がいるため、入村不可にできません。',
            (bool) $village->stationed_characters_exists => '駐屯中の妖精がいるため、入村不可にできません。',
            default => null,
        };
    }

    private function ensureCanDisable(Village $village): void
    {
        if ($reason = $this->disableReason($village)) {
            // 一括変更でどのマスが原因か特定できるようにする。
            abort(409, "{$village->hex_id}　{$reason}");
        }
    }

    public function getVillageSettings()
    {
        return response()->json($this->getRegisteredVillagesResponse(settings: true));
    }

    public function updateDevelopability(Request $request, string $hex)
    {
        // キーの送り忘れで上書きを解除しない。明示的な null は地形への復帰。
        $choice = $request->validate(['is_developable' => ['present', 'nullable', 'boolean']])['is_developable'];

        return DB::transaction(function () use ($hex, $choice) {
            $village = Village::where('hex_id', $hex)->lockForUpdate()->firstOrFail();
            $terrain = $village->terrain()->sharedLock()->firstOrFail();
            $village->setRelation('terrain', $terrain);
            // 入村・駐屯先確定と同じ村行をロックした後に、画面表示時の状態を再確認する。
            $village->loadExists(self::OCCUPANCY);
            $wasDevelopable = $village->hasSpiritTree();

            // サーバー上の最新の地形と異なるときだけ村に値を残す。通行や既存の所属は変更しない。
            $default = $terrain->is_developable === true;
            $village->is_developable = $choice === null || (bool) $choice === $default ? null : (bool) $choice;
            // 「地形に戻す」でも実効値が可から不可へ変わる場合は同じ制限を適用する。
            if ($wasDevelopable && ! $village->hasSpiritTree()) {
                $this->ensureCanDisable($village);
            }
            $village->save();

            return response()->json([
                'hex_id' => $village->hex_id,
                'terrain_code' => $terrain->code,
                'terrain_name' => $terrain->name,
                'terrain_color' => $terrain->color,
                'is_developable' => $village->hasSpiritTree(),
                ...$this->developabilitySettings($village),
            ]);
        });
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

            return $this->getVillageSettings();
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

        DB::transaction(function () use ($insertData, $validated, $hexIds, $terrainCode) {
            // 一括変更で入村可否が変わるのは、地形を継承している既存の村だけ。
            $terrain = Terrain::whereKey($terrainCode)->sharedLock()->firstOrFail();
            if ($terrain->is_developable !== true) {
                $inheriting = Village::whereIn('hex_id', $hexIds)->whereNull('is_developable')
                    ->with(['terrain' => fn ($query) => $query->sharedLock()])
                    ->orderBy('id')->lockForUpdate()->get(['id', 'hex_id', 'terrain_code', 'is_developable']);
                // 全件を確認してから書き込み、拒否時は新規マスや隣接関係も含めて変更しない。
                foreach ($inheriting->loadExists(self::OCCUPANCY) as $village) {
                    if ($village->hasSpiritTree()) {
                        $this->ensureCanDisable($village);
                    }
                }
            }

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

        return $this->getVillageSettings();
    }
}

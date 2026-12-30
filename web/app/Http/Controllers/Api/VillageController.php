<?php

namespace App\Http\Controllers\Api;

use App\Enums\VillageDropSource;
use App\Http\Controllers\Controller;
use App\Models\Terrain;
use App\Models\Village;
use App\Models\VillageNeighbor;
use App\Services\VillageFounding;
use App\Services\TerrainPublisher;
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
        $villages = ($query ?? Village::query())
            ->with(['terrain:code,name,color,can_pass,is_developable,is_territory_eligible']) // 地形名・色と村設定の既定値を取得
            ->select(['id', 'hex_id', 'terrain_code', 'name', 'can_pass', 'is_developable', 'is_territory_eligible', 'center_village_id', 'disbands_at', 'level'])
            // 管理用の一覧でだけ、各村の在籍・駐屯の有無をまとめて取得する。
            ->when($settings, fn (Builder $villages) => $villages->withExists(self::OCCUPANCY))
            // ワールドの範囲取得では品目の有無だけを返す。明細は村を開いたときに取得する。
            ->when($query !== null, fn (Builder $villages) => $villages->addSelect('flag_filename')
                ->withExists(['availableSpecialDropItems as has_village_items', 'availableGpsDropItems as has_gps_items']))
//            ->where('prefecture_id', 28)
            ->get();

        // 通常の地図は余白も含めて取得済み。精霊樹と同じ判定で中心を引き、周囲のマスごとの再検索を避ける。
        $centers = [];
        if (! $settings) {
            foreach ($villages as $village) {
                if ($village->hasSpiritTree()) {
                    $centers[$village->id] = $village->hex_id;
                }
            }
        }

        $worldMap = $query !== null;

        return $villages->map(function ($village) use ($settings, $centers, $worldMap) {
            $center = $worldMap ? ($centers[$village->center_village_id] ?? null) : null;

            return [
                'hex_id' => $village->hex_id,
                ...($center !== null ? ['center_hex_id' => $center] : []),
                'terrain_code' => $village->terrain_code,
                'terrain_name' => $village->terrain?->name,
                'terrain_color' => $village->terrain?->color,
                'name' => $village->name ?? '',
                'can_pass' => $village->can_pass,
                // 未開村の平地と周囲6マスには精霊樹を描画しない。管理画面では地形・個別設定の判定を表示する。
                'is_developable' => $settings ? $village->is_developable === true : isset($centers[$village->id]),
                // 精霊樹の描画条件とは別に、旗ボタン用の駐屯可否を渡す。
                ...($worldMap ? ['can_station' => $village->allowsStationing()] : []),
                ...($settings ? $this->developabilitySettings($village) : []),
                'level' => $village->level,
                ...($village->flag_filename ? ['flag_url' => $village->flagUrl()] : []),
                // 片方の在庫が尽きても、もう一方で収穫可能ならクリスタルを残す。
                ...($village->has_village_items === null ? [] : ['has_village_items' => $village->has_village_items || $village->has_gps_items]),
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
        $territory = $village->getRawOriginal('is_territory_eligible');

        return [
            'terrain_is_developable' => $village->terrain?->is_developable,
            'is_developable_override' => $raw === null ? null : (bool) $raw,
            'disable_reason' => $this->disableReason($village),
            // 中心にできない川や橋も、村の周囲には含められる。
            'is_territory_eligible' => $village->is_territory_eligible === true,
            'terrain_is_territory_eligible' => $village->terrain?->is_territory_eligible,
            'is_territory_eligible_override' => $territory === null ? null : (bool) $territory,
            'territory_role' => $this->territoryRole($village),
        ];
    }

    // 村人が0人になっても、廃村の処理が完了するまで中心と周囲の区画は保持する。
    private function territoryRole(Village $village): ?string
    {
        if ($village->center_village_id === null) {
            return null;
        }

        return (int) $village->center_village_id === (int) $village->id ? 'center' : 'surrounding';
    }

    // 操作前の案内と、一覧取得後に村人や妖精が増えた場合のエラーを揃える。
    private function disableReason(Village $village): ?string
    {
        return match (true) {
            $village->residents_exists && $village->stationed_characters_exists => '村人と駐屯中の妖精がいるため、入村不可にできません。',
            (bool) $village->residents_exists => '村人がいるため、入村不可にできません。',
            (bool) $village->stationed_characters_exists => '駐屯中の妖精がいるため、入村不可にできません。',
            $this->territoryRole($village) === 'center' => '開村済みの中心拠点を不可に変更できません。',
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
        // 片方だけを送り、もう片方を古い画面の値で上書きしない。
        $territory = $request->exists('is_territory_eligible');
        $field = $territory ? 'is_territory_eligible' : 'is_developable';
        $other = $territory ? 'is_developable' : 'is_territory_eligible';
        $choice = $request->validate([$field => ['present', 'nullable', 'boolean'], $other => ['missing']])[$field];

        return DB::transaction(function () use ($hex, $choice, $field, $territory) {
            $village = Village::where('hex_id', $hex)->lockForUpdate()->firstOrFail();
            $terrain = $village->terrain()->sharedLock()->firstOrFail();
            // 古い管理画面から直接「可」を送っても、固定地形では両方の上書きを拒否する。
            abort_if($terrain->settlement_locked && (bool) $choice, 409, 'この地形は村の中心・周囲に設定できません。');
            $village->setRelation('terrain', $terrain);
            // 入村・駐屯先確定と同じ村行をロックした後に、画面表示時の状態を再確認する。
            $village->loadExists(self::OCCUPANCY);
            $wasDevelopable = $village->is_developable === true;

            // サーバー上の最新の地形と異なるときだけ村に値を残す。通行や既存の所属は変更しない。
            $default = $terrain->{$field} === true;
            $village->{$field} = $choice === null || (bool) $choice === $default ? null : (bool) $choice;
            // 「地形に戻す」でも実効値が可から不可へ変わる場合は同じ制限を適用する。
            if ($wasDevelopable && ! $village->is_developable) {
                $this->ensureCanDisable($village);
            }
            if ($territory && ! $village->is_territory_eligible) {
                $this->ensureCanExclude($village);
            }
            $village->save();

            return response()->json([
                'hex_id' => $village->hex_id,
                'terrain_code' => $terrain->code,
                'terrain_name' => $terrain->name,
                'terrain_color' => $terrain->color,
                'is_developable' => $village->is_developable === true,
                ...$this->developabilitySettings($village),
            ]);
        }, 3);
    }

    private function ensureCanExclude(Village $village): void
    {
        // 個別設定と一括地形変更のどちらからも、開村済みの周囲を欠かさない。
        abort_if($this->territoryRole($village) === 'surrounding', 409,
            "{$village->hex_id}　開村済みの村の周囲6マスを不可に変更できません。");
    }

    public function updateTerrainEligibility(Request $request, string $terrain)
    {
        // 地形の既定値は継承中の全マスに効くため、画面を開いてから他の管理者が編集した場合は確認し直す。
        $data = $request->validate([
            'is_territory_eligible' => ['required', 'boolean'],
            'expected_is_territory_eligible' => ['required', 'boolean'],
        ]);

        return DB::transaction(function () use ($terrain, $data) {
            $row = Terrain::lockForUpdate()->findOrFail($terrain);
            // マスの個別指定だけでなく、地形全体からの変更も防ぐ。
            abort_if($row->settlement_locked && $data['is_territory_eligible'], 409, 'この地形は村の周囲に設定できません。');
            abort_if($row->is_territory_eligible !== (bool) $data['expected_is_territory_eligible'], 409,
                '地形の設定が更新されました。再読み込みしてから変更してください。');

            // 開村・地形の付替え・上書き解除側も同じ地形を共有ロックする。個別に「可」を指定したマスは影響を受けない。
            if (! $data['is_territory_eligible']) {
                $used = $row->villages()->whereNull('is_territory_eligible')
                    ->whereColumn('center_village_id', '<>', 'id')->value('hex_id');
                abort_if($used !== null, 409, "{$used}　開村済みの村の周囲6マスがこの地形を継承しています。");
            }
            $row->is_territory_eligible = (bool) $data['is_territory_eligible'];
            $row->save();

            return response()->json($row->only('code', 'name', 'is_developable', 'is_territory_eligible', 'settlement_locked'));
        }, 3);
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

        // 地形を検証済みの端末には差分のみ。旧端末・初回の静的配信障害時は従来の一覧を維持する。
        if ($request->query('layer') === 'dynamic') {
            $cells = $request->boolean('selection')
                ? VillageFounding::selection($query, dynamic: true)
                : $this->dynamicCells($query);

            return response()->json(['cells' => $cells])->header('Cache-Control', 'private, no-store');
        }

        // 初回の村選択では表示範囲の外にある隣接マスも含めて開村可否を確認する。
        if ($request->boolean('selection')) {
            return response()->json(VillageFounding::selection($query));
        }

        return response()->json($this->getRegisteredVillagesResponse($query));
    }

    /** 地形マスタの結合と全空き地のモデル化を避ける。限定品は未開村のマスにも設定できる。 */
    private function dynamicCells(Builder $query): array
    {
        $villages = $query->where(function (Builder $q) {
            $q->whereNotNull('center_village_id')->orWhereNotNull('disbands_at')
                ->orWhereNotNull('name')->orWhereNotNull('flag_filename')->orWhere('level', '<>', 1)
                ->orWhereNotNull('can_pass')->orWhereNotNull('is_developable')->orWhereNotNull('is_territory_eligible');
            foreach (VillageDropSource::cases() as $source) {
                $q->orWhereIn('id', DB::table($source->itemsTable())->select('village_id')->where('remaining_quantity', '>', 0));
            }
        })->select(['id', 'hex_id', 'center_village_id', 'disbands_at', 'name', 'flag_filename',
            'level', 'can_pass', 'is_developable', 'is_territory_eligible'])
            ->withExists(['availableSpecialDropItems as has_village_items', 'availableGpsDropItems as has_gps_items'])
            ->get();

        $centers = $villages->filter(fn (Village $v) => $v->id === $v->center_village_id)->pluck('hex_id', 'id');
        $cells = [];
        foreach ($villages as $v) {
            // NULL（地形を継承）と明示的な禁止を区別し、アクセサの地形別追加クエリを発生させない。
            $cell = ['hex_id' => $v->hex_id];
            foreach (['can_pass', 'is_developable', 'is_territory_eligible'] as $key) {
                if ($v->getRawOriginal($key) !== null) {
                    $cell[$key] = (bool) $v->getRawOriginal($key);
                }
            }
            $cell += array_filter([
                'center_hex_id' => $centers->get($v->center_village_id),
                'expired' => $v->disbands_at && ! $v->disbands_at->isFuture(),
                'name' => $v->name, 'flag_url' => $v->flag_filename ? $v->flagUrl() : null,
                'level' => (int) $v->level === 1 ? null : (int) $v->level,
                'has_village_items' => $v->has_village_items || $v->has_gps_items,
            ], fn ($value) => $value !== null && $value !== false && $value !== '');
            if (count($cell) > 1) {
                $cells[] = $cell;
            }
        }
        return $cells;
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
                // 隣接関係を消す前に全対象をロックし、無人の村を含めて確保済みの区画は削除させない。
                $targets = Village::whereIn('hex_id', $hexIds)->orderBy('id')->lockForUpdate()
                    ->get(['id', 'hex_id', 'center_village_id']);
                foreach ($targets->loadExists(self::OCCUPANCY) as $target) {
                    abort_if($target->center_village_id !== null, 409, "{$target->hex_id}　開村済みの村の土地は削除できません。");
                    $this->ensureCanDisable($target);
                }
                // VillageNeighbor モデルを使って関連する隣接レコードを削除
                VillageNeighbor::whereIn('hex_id', $hexIds)
                    ->orWhereIn('neighbor_hex_id', $hexIds)
                    ->delete();

                // マス本体の削除
                Village::whereIn('hex_id', $hexIds)->delete();
                TerrainPublisher::local()->changed();
            }, 3);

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
            // 開村処理と同じくマスをID順に確保してから地形を読み、更新中の領域変更を防ぐ。
            $targets = Village::whereIn('hex_id', $hexIds)->orderBy('id')->lockForUpdate()
                ->get(['id', 'hex_id', 'terrain_code', 'is_developable', 'is_territory_eligible', 'center_village_id']);
            $terrain = Terrain::whereKey($terrainCode)->sharedLock()->firstOrFail();
            // 固定地形に変更する時だけ、旧地形の個別設定を解除して通行可・中心不可・周囲不可を継承する。
            // 開村済みの土地と駐屯中の妖精は、元の設定が上書きされている場合も保護する。
            $locked = $terrain->settlement_locked;
            if ($locked) {
                $insertData = array_map(fn (array $cell) => [
                    'terrain_code' => $terrain->code, 'can_pass' => null,
                    'is_developable' => null, 'is_territory_eligible' => null,
                ] + $cell, $insertData);
            }
            if ($locked || $terrain->is_developable !== true) {
                $inheriting = $targets->filter(fn (Village $village) => $locked || $village->getRawOriginal('is_developable') === null)
                    ->load(['terrain' => fn ($query) => $query->sharedLock()]);
                // 全件を確認してから書き込み、拒否時は新規マスや隣接関係も含めて変更しない。
                foreach ($inheriting->loadExists(self::OCCUPANCY) as $village) {
                    if ($locked || $village->is_developable === true) {
                        $this->ensureCanDisable($village);
                    }
                }
            }
            if ($locked || ! $terrain->is_territory_eligible) {
                foreach ($targets as $village) {
                    if ($locked || $village->getRawOriginal('is_territory_eligible') === null) {
                        $this->ensureCanExclude($village);
                    }
                }
            }

            // 重複した hex_id は更新し、マスと隣接関係を同じトランザクションで保存する。
            Village::upsert($insertData, ['hex_id']);
            // upsert はモデルの saved を発火しない。何マス登録しても予約は一度だけ。
            TerrainPublisher::local()->changed();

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
        }, 3);

        return $this->getVillageSettings();
    }
}

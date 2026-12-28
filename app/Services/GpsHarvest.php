<?php

namespace App\Services;

use App\Enums\CharacterSpecialty;
use App\Enums\VillageDropSource;
use App\Models\Item;
use App\Models\User;
use App\Models\Village;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use LogicException;

final class GpsHarvest
{
    private const CELL_HOURS = 3;
    private const GLOBAL_MINUTES = 5;

    public function __construct(private readonly GpsCellResolver $resolver) {}

    /** 収穫する本人の所属だけを確認する。現在地のマスは開発不可でもよい。 */
    public static function requireMembership(User $user): void
    {
        abort_unless($user->village_id, 409, '先に所属村を選んでください。');
    }

    /** 直近の成功だけで、全マス共通の待ち時間と再表示する結果を判断する。マス別の期限は測位時に返す。 */
    public function status(int $owner): array
    {
        return $this->response($this->state($owner));
    }

    public function preview(User $user, array $position): array
    {
        [$village] = $this->target($this->locate($position));
        $mastery = HuntingMastery::forTarget($user->id, $user->village_id, $village->id);
        $bonus = VillageTerritory::bonusPercent($user->village_id, $village->terrain_code);

        return [
            'hex_id' => $village->hex_id, 'name' => $village->display_name, 'terrain_name' => $village->terrain->name,
            // 地形が判明したプレビューだけ、本人の所属村で補正した実際の割合を返す。
            'terrain_bonus_percent' => $bonus, 'drop_rates' => TerrainDropBonus::percentages($this->weights($bonus)),
            'personal_bps' => $mastery['personal_bps'], 'tree_bps' => $mastery['village_bps'],
            'warehouse_full' => $this->warehouseFull($user->id),
            // プレビューには表示項目だけを渡し、配置数や抽選の重みは公開しない。
            'special_items' => $village->gpsDropItemPreviews()
                ->map(fn ($item) => Arr::only((array) $item, ['code', 'name', 'category_code', 'rarity'])),
        ] + $this->response($this->state($user->id), $village->hex_id);
    }

    public function collect(int $owner, array $position): array
    {
        $requestId = strtolower($position['request_id']);
        // 通信途絶後の再送には再測位不要。新たな収穫の座標変換はロックを取る前に済ませる。
        if ($replay = $this->checkTurn($this->state($owner), $requestId, $position['hex_id'])) {
            return $replay;
        }
        $hex = $this->locate($position);
        abort_if($hex !== $position['hex_id'], 422, '現在地のマスが変わりました。もう一度測位してください。');

        return DB::transaction(function () use ($owner, $requestId, $hex) {
            // 既存の倉庫操作と同じ行を先にロックし、同時に届いた別端末の申込と初回の二重付与を防ぐ。
            $user = User::query()->lockForUpdate()->findOrFail($owner);
            // 測位中に所属が解除された場合は、抽選や待ち時間の更新より先に止める。
            self::requireMembership($user);
            // ロック後に取り直した状態だけを更新元にし、他端末で確定した別マスの期限も保持する。
            $state = $this->state($owner);
            if ($replay = $this->checkTurn($state, $requestId, $hex)) {
                return $replay;
            }
            [$village, $slots] = $this->target($hex, true);
            abort_if($this->warehouseFull($owner), 409, '倉庫がいっぱいです。空きを作ってから収穫してください。');

            // 受け取り開始時に空きがあれば、追加抽選を含めて全量を倉庫と図鑑へ反映する。
            $mastery = HuntingMastery::forTarget($owner, $user->village_id, $village->id);
            // 表示後の移籍にも対応し、確定時の所属と測位した地形から再計算する。
            $bonus = VillageTerritory::bonusPercent($user->village_id, $village->terrain_code);
            $rewards = $this->draw($village->id, $slots, $mastery, $this->weights($bonus));
            // 位置と待ち時間の確認を通った収穫だけが箱を動かす。再送は保存済みの明細を返す。
            array_push($rewards, ...app(TreasureChests::class)->findAt($village->id, $owner, 'gps'));
            foreach ($rewards as $item) {
                WarehouseStock::change($owner, $item['item_id'], $item['quantity']);
            }
            $rewards = HarvestCollection::record($owner, $rewards);
            foreach ($rewards as $index => $line) {
                $rewards[$index]['is_new'] = $line['first_harvest'] ?? false;
                unset($rewards[$index]['first_harvest']);
            }
            $gains = HuntingMastery::recordGps($owner, $user->village_id, $village->id);

            // 待ち時間の開始は成功時。位置情報や測位履歴は結果に含めない。
            $at = CarbonImmutable::now(config('app.timezone'));
            // 5分に1回、直近3時間分なので最大36マス。座標や全期間の行動履歴は保持しない。
            $cells = array_filter($this->cells($state), fn (int $until) => $until > $at->getTimestampMs());
            $cells[$hex] = $at->addHours(self::CELL_HOURS)->getTimestampMs();
            $result = [
                'name' => $village->display_name, 'terrain_name' => $village->terrain->name,
                'harvested_at' => $at->toISOString(), 'rewards' => $rewards,
            ] + $gains;
            DB::table('gps_harvest_states')->updateOrInsert(['user_id' => $owner], [
                'request_id' => $requestId, 'harvested_at' => $at->format('Y-m-d H:i:s.v'),
                'cell_cooldowns' => json_encode($cells, JSON_THROW_ON_ERROR),
                'result' => json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);

            return $this->response($this->state($owner), $hex);
        }, 3);
    }

    private function locate(array $position): string
    {
        // 端末の時刻ずれは少し許容する。古い測位値で別の場所の報酬を受け取ることはできない。
        $age = now()->getTimestampMs() - $position['measured_at'];
        abort_unless($age >= -30000 && $age <= 60000, 422, '新しい位置情報が必要です。端末の時刻を確認して再度測位してください。');

        return $this->resolver->resolve($position['latitude'], $position['longitude']);
    }

    /** 現在地の入村条件・妖精・経路に依存せず、現地で通常の7枠が揃ったマスだけを対象にする。 */
    private function target(string $hex, bool $lock = false): array
    {
        $village = Village::query()->where('hex_id', $hex)
            ->when($lock, fn ($query) => $query->sharedLock())
            ->with('terrain.harvestSlots.item.category')->first();
        abort_unless($village?->terrain, 422, '現在地は現地収穫の対象エリア外です。');
        $slots = [];
        foreach ($village->terrain->harvestSlots as $slot) {
            $slots[$slot->rarity][$slot->specialty?->value ?? 0] = $slot->item;
        }
        $unavailable = 'このマスには収穫品が設定されていません。';
        abort_unless($village->terrain->harvestSlots->count() === 7 && isset($slots['epic'][0]), 422, $unavailable);
        foreach (CharacterSpecialty::cases() as $type) {
            abort_unless(isset($slots['normal'][$type->value], $slots['rare'][$type->value], $slots['super_rare'][$type->value]), 422, $unavailable);
        }

        return [$village, $slots];
    }

    private function draw(int $village, array $slots, array $mastery, array $weights): array
    {
        // 基本の1回と、加算前の個人・精霊樹それぞれによる追加抽選。妖精の装備や持ち込みは使わない。
        $origins = HuntingMastery::drawOrigins(1, $mastery['personal_bps'], $mastery['village_bps']);
        $rewards = [];
        foreach ($origins as $bonus) {
            $rarity = $this->rarity($weights);
            $group = $rarity === 'epic' ? 0 : CharacterSpecialty::cases()[random_int(0, 1)]->value;
            $rewards[] = $this->line($slots[$rarity][$group], $rarity, false, $bonus);
        }
        // 村独自品は通常抽選数にかかわらずGPS専用の在庫から1回だけ。
        $special = VillageSpecialDrops::draw($village, VillageDropSource::Gps);
        if ($special) {
            $rewards[] = $this->line($special[0], $special[1], true, null);
        }

        return $rewards;
    }

    private function weights(int $terrainBonus): array
    {
        $rates = config('gps-harvest.drop_rates');
        if (array_sum($rates) !== 100 || min($rates) < 0) {
            throw new LogicException('GPS収穫の通常ドロップ率は0以上、合計100%で設定してください。');
        }
        return TerrainDropBonus::apply($rates, $terrainBonus);
    }

    private function rarity(array $weights): string
    {
        // 小数点以下の補正を丸めず、上限処理後の総口数から抽選する。
        $roll = random_int(1, array_sum($weights));
        foreach ($weights as $rarity => $rate) {
            $roll -= $rate;
            if ($roll <= 0) {
                return $rarity;
            }
        }
        throw new LogicException('GPS収穫の当選範囲が一致しません。');
    }

    private function line(Item $item, string $rarity, bool $special, ?string $bonus): array
    {
        return [
            'item_id' => $item->id, 'code' => $item->code, 'name' => $item->name, 'category' => $item->category->code,
            'rarity' => $rarity, 'quantity' => 1, 'village_bonus' => $special, 'mastery_bonus' => $bonus,
        ];
    }

    private function warehouseFull(int $owner): bool
    {
        return WarehouseStock::used($owner) >= WarehouseStock::capacity($owner);
    }

    private function state(int $owner): ?object
    {
        return DB::table('gps_harvest_states')->where('user_id', $owner)->first();
    }

    /** 同じ受付番号には前回結果を返し、別の受付番号では同じマスなら3時間後、別マスなら最短5分後まで収穫を断る。 */
    private function checkTurn(?object $state, string $requestId, string $hex): ?array
    {
        if ($state?->request_id === $requestId) {
            // 再送では申告されたマスを使わず、最後に成功した（期限が最も遅い）マスの応答を再現する。
            $cells = $this->cells($state);
            return $this->response($state, $cells ? array_search(max($cells), $cells, true) : null);
        }
        abort_if($this->cellTime($state, $hex) !== null, 409, 'このマスでの収穫は、前回から3時間後にできます。');
        abort_if($this->nextTime($state) !== null, 409, '次の収穫まで時間が残っています。現在地を再確認してください。');

        return null;
    }

    /** @return array<string,int> */
    private function cells(?object $state): array
    {
        return json_decode($state?->cell_cooldowns ?? '{}', true, flags: JSON_THROW_ON_ERROR);
    }

    private function cellTime(?object $state, string $hex): ?CarbonImmutable
    {
        $until = $this->cells($state)[$hex] ?? null;

        return $until !== null && $until > now()->getTimestampMs() ? CarbonImmutable::createFromTimestampMs($until) : null;
    }

    private function nextTime(?object $state): ?CarbonImmutable
    {
        if (! $state) {
            return null;
        }
        // 移行前の成功分だけは、どのマスだったか推測せず従来の3時間を満了させる。
        $last = CarbonImmutable::parse($state->harvested_at, config('app.timezone'));
        $next = $state->cell_cooldowns === null ? $last->addHours(self::CELL_HOURS) : $last->addMinutes(self::GLOBAL_MINUTES);

        return $next->isFuture() ? $next : null;
    }

    private function response(?object $state, ?string $hex = null): array
    {
        return [
            'server_time' => now()->toISOString(),
            'next_available_at' => $this->nextTime($state)?->toISOString(),
            // 他のマスの期限一覧は送らない。両方の制限が終わった時点で収穫できる。
            'cell_available_at' => $hex === null ? null : $this->cellTime($state, $hex)?->toISOString(),
            // 表示した通常品の提供割合と実際のレアリティ抽選を同じ設定に揃える。
            'drop_rates' => config('gps-harvest.drop_rates'),
            'last_result' => $state ? json_decode($state->result, true, flags: JSON_THROW_ON_ERROR) : null,
        ];
    }
}

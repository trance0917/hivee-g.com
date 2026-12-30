<?php

namespace App\Services;

use App\Enums\CharacterSpecialty;
use App\Models\Character;
use App\Models\Item;
use App\Models\Terrain;
use App\Models\TerrainHarvestItem;
use LogicException;

final class HarvestDropCalculator
{
    private const BASIS = 10_000;

    /** 1回の収穫で当たる7枠。確率は各 weight ÷ 全枠の weight 合計で求める。
     * @return list<array{specialty: ?CharacterSpecialty, rarity: string, weight: int}>
     */
    public function weights(CharacterSpecialty $specialty, int $level, int $gatheringBonus = 0, int $terrainBonus = 0): array
    {
        $maxLevel = max(array_keys(config('progression.character')));
        $steps = max(1, min($level, $maxLevel)) - 1;
        $config = config('harvest.drop_rates');
        $epic = $this->levelRate($config['epic'], $steps);
        $base = $config['base_weights'];
        $total = array_sum($base);
        if ($total <= 0 || min($base) < 0) {
            throw new LogicException('各レアリティの重みは0以上、合計は正にしてください。');
        }
        // 系統内の確率の分母は total × BASIS。レベル補正を加えても途中で丸めずに保持する。
        $rates = array_map(static fn (int $weight): int => $weight * self::BASIS, $base);
        foreach (['rare', 'super_rare'] as $rarity) {
            $increase = $steps * $config['per_level'][$rarity] * $total;
            $rates[$rarity] += $increase;
            $rates['normal'] -= $increase;
        }
        if (min($rates) < 0) {
            throw new LogicException('レベル補正後の収穫確率が負になっています。');
        }

        // エピックの引き下げ分はノーマルだけに戻す。レア・スーパーレアの絶対確率は保つ。
        // エピック確定などの設定でも、専用枠は残りの範囲内で配る。
        $reserve = $config['normal_only_bps'] ?? 0;
        if (! is_int($reserve) || $reserve < 0 || $reserve > self::BASIS) {
            throw new LogicException('ノーマル専用枠は0から10000までの整数で設定してください。');
        }
        $normalOnly = min($reserve, self::BASIS - $epic);
        $shared = self::BASIS - $epic - $normalOnly;
        // 系統の2:1配分は倍率を掛けた後に行い、追加補正で端数を失わないようにする。
        $weights = array_map(static fn (int $rate) => $shared * $rate, $rates);
        $weights['normal'] += $normalOnly * $total * self::BASIS;
        $weights['epic'] = $total * self::BASIS * $epic;

        if ($gatheringBonus > 0) {
            // 優遇枠の増分は2つのノーマルから得意:他＝2:1で負担する。
            $normalTotal = $weights['normal'];
            $rareTotal = array_sum($weights) - $normalTotal;
            // テスト用のエピック確定設定など、ノーマルに余地がなければ元の配分を保つ。
            if ($rareTotal * $gatheringBonus <= $normalTotal * 100) {
                $weights = TerrainDropBonus::apply($weights, $gatheringBonus);
            }
        }

        // 採集妖精による補正後の率に、当人の村の倍率を掛ける。共通エピック枠は最後に1つだけ作る。
        $weights = TerrainDropBonus::apply($weights, $terrainBonus);
        $slots = [];
        foreach (CharacterSpecialty::cases() as $group) {
            $share = $group === $specialty ? 2 : 1;
            foreach (array_keys($rates) as $rarity) {
                $slots[] = ['specialty' => $group, 'rarity' => $rarity, 'weight' => $share * $weights[$rarity]];
            }
        }
        $slots[] = ['specialty' => null, 'rarity' => 'epic', 'weight' => 3 * $weights['epic']];

        return $slots;
    }

    /** 遠征前の見込みも抽選と同じ7枠から集計する。村独自品は別抽選なので含めない。 */
    public function percentages(Character $fairy, int $gatheringBonus, int $terrainBonus): array
    {
        $totals = [];
        foreach ($this->weights($fairy->specialty, $fairy->level, $gatheringBonus, $terrainBonus) as $slot) {
            $rarity = $slot['rarity'];
            $totals[$rarity] = ($totals[$rarity] ?? 0) + $slot['weight'];
        }
        $sum = array_sum($totals);

        // エピックの基礎率に2つの倍率を掛けた端数（例 2.09825%）も表示する。
        return array_map(static fn (int $weight) => round(100 * $weight / $sum, 5), $totals);
    }

    /** サーバー側の妖精の系統・レベルから、品目を引くための枠を1つ選ぶ。
     * @return array{specialty: ?CharacterSpecialty, rarity: string}
     */
    public function draw(Character $character, int $gatheringBonus = 0, int $terrainBonus = 0): array
    {
        $slots = $this->weights($character->specialty, $character->level, $gatheringBonus, $terrainBonus);
        $ticket = random_int(1, array_sum(array_column($slots, 'weight')));
        foreach ($slots as $slot) {
            $ticket -= $slot['weight'];
            if ($ticket <= 0) {
                return ['specialty' => $slot['specialty'], 'rarity' => $slot['rarity']];
            }
        }

        throw new LogicException('収穫枠の抽選範囲が一致しません。');
    }

    /** 収穫処理から呼ぶ入口。1回の抽選結果を収穫地の実際の品目に解決する。 */
    public function drawItem(Character $character, Terrain $terrain): Item
    {
        return $this->drawSlot($character, $terrain)->item;
    }

    /** 系統・レア度は当選した枠で判定する。同じ品が複数の枠にあっても正しく区別する。 */
    public function drawSlot(Character $character, Terrain $terrain, int $gatheringBonus = 0, int $terrainBonus = 0): TerrainHarvestItem
    {
        $slot = $this->draw($character, $gatheringBonus, $terrainBonus);
        return $terrain->harvestSlots()
            ->where('specialty', $slot['specialty']?->value)
            ->where('rarity', $slot['rarity'])
            ->firstOrFail();
    }

    private function levelRate(array $setting, int $steps): int
    {
        $rate = $setting['base'] + $setting['per_level'] * $steps;
        if (! is_int($rate) || $rate < 0 || $rate > self::BASIS) {
            throw new LogicException('収穫確率は0から10000までの整数で設定してください。');
        }

        return $rate;
    }
}

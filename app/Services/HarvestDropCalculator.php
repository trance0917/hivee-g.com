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
    public function weights(CharacterSpecialty $specialty, int $level): array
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

        // エピックを先に確保し、残りを得意系統2：他系統1に配る。
        $slots = [];
        foreach (CharacterSpecialty::cases() as $group) {
            $share = ($group === $specialty ? 2 : 1) * (self::BASIS - $epic);
            foreach ($rates as $rarity => $rate) {
                $slots[] = ['specialty' => $group, 'rarity' => $rarity, 'weight' => $share * $rate];
            }
        }
        $slots[] = ['specialty' => null, 'rarity' => 'epic', 'weight' => 3 * $total * self::BASIS * $epic];

        return $slots;
    }

    /** サーバー側の妖精の系統・レベルから、品目を引くための枠を1つ選ぶ。
     * @return array{specialty: ?CharacterSpecialty, rarity: string}
     */
    public function draw(Character $character): array
    {
        $slots = $this->weights($character->specialty, $character->level);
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
    public function drawSlot(Character $character, Terrain $terrain): TerrainHarvestItem
    {
        $slot = $this->draw($character);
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

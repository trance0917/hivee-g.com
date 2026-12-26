<?php

namespace App\Services;

use App\Models\Character;
use App\Models\EquipmentDefinition;
use Illuminate\Support\Collection;

final class WeaponEffects
{
    private const LABELS = [
        // 収穫の倍率とは独立した討伐用の装備効果。
        'boss_attack_pct' => '討伐攻撃力（%）',
        'boss_hp_pct' => '最大HP（%）',
        'move_speed' => '移動速度',
        // 範囲はマス数。移動速度や実際の経路長とは別の装備効果。
        'station_range' => '駐屯範囲（マス）',
        // ボス討伐には距離の上限がないため、狩場の範囲だけを案内する。
        'hunting_range' => '収穫範囲（マス）',
        'bag_capacity' => 'カバンの重量上限',
        'hunting_normal_quantity' => '狩猟ノーマルの獲得数',
        'hunting_rare_quantity' => '狩猟レアの獲得数',
        'gathering_normal_quantity' => '採集ノーマルの獲得数',
        'gathering_rare_quantity' => '採集レアの獲得数',
    ];

    /** ショップ・装備・製作の説明は、実際の効果と同じマスタから返す。 */
    public static function describe(EquipmentDefinition $definition): array
    {
        $type = $definition->weaponType;
        $label = static function ($effect): string {
            $unit = match ($effect->operation) {
                'percent' => '%',
                'percentage_points' => 'ポイント',
                default => '',
            };
            $value = (float) $effect->value;
            return (self::LABELS[$effect->stat_code] ?? $effect->stat_code).' '.($value >= 0 ? '+' : '').$value.$unit;
        };

        return ['type' => $type->name, 'specialty' => $type->bonus_specialty->value,
            'base' => $definition->effects->map($label)->values(), 'bonus' => $type->effects->map($label)->values()];
    }

    /** 系統は装備を許可する条件ではなく、追加効果を発動する条件。遠征先でも有効。 */
    public static function active(Character $fairy, ?Collection $equipment = null): Collection
    {
        // 複数の妖精を表示する場合は、効果まで一括取得済みの装備を使う。
        $equipment ??= $fairy->equippedItems()
            ->with(['equipmentDefinition.effects', 'equipmentDefinition.weaponType.effects', 'equipmentDefinition.equipmentSet.effects'])->get();
        $effects = collect();
        foreach ($equipment as $item) {
            $definition = $item->equipmentDefinition;
            if (!$definition) {
                continue;
            }
            $effects = $effects->concat($definition->effects);
            $type = $definition->weaponType;
            if ($type && $type->bonus_specialty === $fairy->specialty) {
                $effects = $effects->concat($type->effects);
            }
        }
        // 同一妖精・同一セットの異なる部位だけを数え、到達した各段階の効果を一度ずつ加える。
        $sets = $equipment->pluck('equipmentDefinition')->filter(fn ($d) => $d?->set_id)->groupBy('set_id');
        foreach ($sets as $pieces) {
            $count = $pieces->pluck('slot_code')->unique()->count();
            $effects = $effects->concat($pieces->first()->equipmentSet->effects->where('required_pieces', '<=', $count));
        }
        return $effects;
    }

    public static function count(Collection $effects, string $stat, int $base): int
    {
        $matching = $effects->where('stat_code', $stat);
        $fixed = $matching->where('operation', 'add')->sum('value');
        $percent = $matching->where('operation', 'percent')->sum('value');

        return max(0, (int) floor(($base + $fixed) * (100 + $percent) / 100));
    }
}

<?php

namespace App\Services;

use App\Models\Character;
use App\Models\EquipmentDefinition;
use Illuminate\Support\Collection;

final class WeaponEffects
{
    private const LABELS = [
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
    public static function active(Character $fairy): Collection
    {
        $weapon = $fairy->equippedItems()->wherePivot('slot_code', 'weapon')
            ->with(['equipmentDefinition.effects', 'equipmentDefinition.weaponType.effects'])->first()?->equipmentDefinition;
        if (!$weapon) {
            return collect();
        }

        return $weapon->weaponType->bonus_specialty === $fairy->specialty
            ? $weapon->effects->concat($weapon->weaponType->effects) : $weapon->effects;
    }

    public static function count(Collection $effects, string $stat, int $base): int
    {
        $matching = $effects->where('stat_code', $stat);
        $fixed = $matching->where('operation', 'add')->sum('value');
        $percent = $matching->where('operation', 'percent')->sum('value');

        return max(0, (int) floor(($base + $fixed) * (100 + $percent) / 100));
    }
}

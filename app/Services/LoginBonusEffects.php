<?php

namespace App\Services;

use App\Enums\CharacterSpecialty;
use App\Models\ConsumableEffect;
use App\Models\Item;
use Illuminate\Database\Eloquent\Collection;

final class LoginBonusEffects
{
    /** 候補にある分類だけをまとめて読み、品目数に比例した問い合わせを防ぐ。 */
    public static function load(Collection $items): void
    {
        $items->where('category.code', 'consumable')->load('consumableEffects');
        $items->where('category.code', 'equipment')->load('equipmentDefinition.effects', 'equipmentDefinition.weaponType.effects');
    }

    /** 管理画面と受け取り箱で、同じ品目1個あたりの効果と利用条件を案内する。 */
    public static function describe(Item $item): array
    {
        if ($item->category->code === 'equipment' && $item->equipmentDefinition?->weaponType) {
            $weapon = WeaponEffects::describe($item->equipmentDefinition);
            $specialty = $weapon['specialty'] === CharacterSpecialty::Hunting->value ? '狩猟' : '採集';

            return [
                ...$weapon['base']->map(fn (string $line) => $weapon['type'].'装備時　'.$line),
                ...$weapon['bonus']->map(fn (string $line) => $specialty.'系の追加効果　'.$line),
            ];
        }
        if ($item->category->code !== 'consumable') {
            return [];
        }
        // 討伐専用品は消費効果マスタを通さず、出発時の定義を参照する。
        if (str_starts_with($item->code, 'boss_') && ($supply = \App\Services\Bosses\Catalog::supplies()[$item->code] ?? null)) {
            return [$supply['label'], $supply['kind'] === 'heal' ? '駐屯中・現地待機中に使用' : '討伐への派遣1回の間有効'];
        }
        // 大鷲は妖精の詳細画面から直接使うため、消費効果マスタに行を持たない。
        if ($item->code === 'basket_eagle') {
            return ['駐屯中の妖精1体のバッグの中身をすべて倉庫へ転送'];
        }

        return $item->consumableEffects->flatMap(static function (ConsumableEffect $effect): array {
            $value = $effect->value;
            // 倉庫で使用できない無効な効果量・期間を、報酬の効果として案内しない。
            if ($value <= 0 || ($effect->duration_seconds !== null && $effect->duration_seconds <= 0)) {
                return [];
            }

            // 花蜜の値は加算率ではなく、1個だけ使ったときの最終倍率。
            return match ($effect->effect_code) {
                'additional_harvest_draws' => ["遠征に参加する全員の通常抽選 +{$value}回", '鈴の持ち込みは妖精1体につき合計 +3回まで'],
                'expedition_exp_percent' => ["遠征に参加する全員の獲得経験値が通常の{$value}%に", '花蜜は妖精1体につき1個まで。併用時は強い順に上乗せ分の全量・1/2・1/3を加算'],
                'warehouse_capacity' => ["倉庫の容量 +{$value}個（".self::durationLabel($effect->duration_seconds).'）'],
                'village_transfer_reset' => ['村移籍の待機時間を即時解除'],
                default => [],
            };
        })->all();
    }

    /** 倉庫拡張の期限は使った時点から数える。秒数を丸めて実際より長く表示しない。 */
    private static function durationLabel(?int $seconds): string
    {
        if ($seconds === null) {
            return '永久';
        }
        $label = '';
        foreach ([86400 => '日', 3600 => '時間', 60 => '分', 1 => '秒'] as $unit => $name) {
            if ($seconds >= $unit) {
                $label .= intdiv($seconds, $unit).$name;
                $seconds %= $unit;
            }
        }

        return $label;
    }
}

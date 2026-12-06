<?php

namespace App\Services;

use App\Enums\CharacterSpecialty;
use App\Models\Character;
use App\Models\EquipmentInstance;
use App\Models\HarvestExpedition;
use App\Models\Item;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ExpeditionHarvest
{
    public function __construct(private readonly HarvestDropCalculator $drops) {}

    public function full(Character $fairy, Collection $effects): bool
    {
        return $this->weight($fairy) >= $this->capacity($fairy, $effects);
    }

    /** 到着時刻・受付順は呼出元が直列化する。村独自枠は鈴やLvによらず妖精ごとに一度。 */
    public function resolve(HarvestExpedition $trip): void
    {
        $members = $trip->members;
        $supplies = $members->pluck('supplies')->collapse();
        $bells = $supplies->sum(fn ($s) => $s['effect'] === 'additional_harvest_draws' ? $s['value'] * $s['quantity'] : 0);
        $nectar = $supplies->firstWhere('effect', 'expedition_exp_percent')['value'] ?? 100;
        $gatherers = $members->where('specialty', CharacterSpecialty::Gathering->value)->count();
        foreach ($members as $m) {
            $fairy = $m->fairy;
            $fairy->level = $m->level;
            $fairy->specialty = CharacterSpecialty::from($m->specialty);
            $effects = collect($m->equipment);
            $awards = [];
            $draws = ExpeditionRules::draws($m->level, $bells);
            for ($i = 0; $i < $draws; $i++) {
                $slot = $this->drops->drawSlot($fairy, $trip->target->terrain, $gatherers);
                $count = $slot->specialty === null ? 1 : WeaponEffects::count($effects,
                    strtolower($slot->specialty->name).'_'.$slot->rarity.'_quantity', 1);
                if ($count > 0) {
                    $awards[] = $this->awardLine($slot->item, $slot->rarity, $count, false);
                }
            }
            if ($special = $this->drawVillageItem($trip->target_id)) {
                $awards[] = $this->awardLine($special[0], $special[1], 1, true);
            }
            $base = array_sum(array_map(fn ($a) => $a['quantity'] * ExpeditionRules::EXPERIENCE[$a['rarity']], $awards));
            $m->update(['rewards' => $awards, 'exp' => ExpeditionRules::experience($base, $m->level, $members->pluck('level')->all(), $nectar)]);
        }
    }

    private function awardLine(Item $item, string $rarity, int $quantity, bool $special): array
    {
        return ['item_id' => $item->id, 'code' => $item->code, 'name' => $item->name, 'category' => $item->category->code,
            'rarity' => $rarity, 'quantity' => $quantity, 'village_bonus' => $special];
    }

    private function weight(Character $fairy): int
    {
        $gear = EquipmentInstance::where('carrier_id', $fairy->id)->join('items', 'items.id', '=', 'equipment_instances.item_id')->sum('items.unit_weight');

        return (int) $gear + (int) DB::table('character_items as bag')->join('items', 'items.id', '=', 'bag.item_id')
            ->where('bag.character_id', $fairy->id)->sum(DB::raw('bag.quantity * items.unit_weight'));
    }

    private function capacity(Character $fairy, Collection $effects): int
    {
        // 基本重量上限に装備効果を適用する。永久増量も導入時には同じ判定箇所へ加える。
        return WeaponEffects::count($effects, 'bag_capacity', 100 + 10 * $fairy->level);
    }

    /** 村の確定率ではずれを含めて1回抽選し、当たった枠内の残存在庫から重み付きで1点選ぶ。 */
    private function drawVillageItem(int $villageId): ?array
    {
        $table = DB::table('village_special_drop_tables')->where('village_id', $villageId)->lockForUpdate()->first();
        if (! $table) {
            return null;
        }
        $roll = random_int(1, 10000);
        if ($roll > $table->normal_rate_bps + $table->rare_rate_bps) {
            return null;
        }
        $rarity = $roll <= $table->normal_rate_bps ? 'normal' : 'rare';
        $pool = DB::table('village_special_drop_items')->where(['village_id' => $villageId, 'rarity' => $rarity])
            ->where('remaining_quantity', '>', 0)->orderBy('id')->lockForUpdate()->get();
        if ($pool->isEmpty()) {
            return null;
        }
        $ticket = random_int(1, (int) $pool->sum('weight'));
        foreach ($pool as $candidate) {
            $ticket -= $candidate->weight;
            if ($ticket <= 0) {
                DB::table('village_special_drop_items')->where('id', $candidate->id)->decrement('remaining_quantity');

                return [Item::findOrFail($candidate->item_id), $rarity];
            }
        }
        throw new \LogicException('村の限定品の抽選範囲が一致しません。');
    }
}

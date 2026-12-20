<?php

namespace App\Services;

use App\Models\Character;
use Illuminate\Database\Eloquent\Collection as Characters;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class CharacterBag
{
    // 詳細とメニューで、通常品の個数と運搬中の装備個体を同じ方法で数える。
    private function entries(array $ids): Builder
    {
        $stacks = DB::table('character_items')->whereIn('character_id', $ids)
            ->selectRaw('character_id, item_id, quantity, NULL AS instance_id');
        $equipment = DB::table('equipment_instances')->whereIn('carrier_id', $ids)
            ->selectRaw('carrier_id AS character_id, item_id, 1 AS quantity, id AS instance_id');

        return DB::query()->fromSub($stacks->unionAll($equipment), 'bag')->join('items as i', 'i.id', '=', 'bag.item_id');
    }

    /** @return array{weight: int, capacity: int, full: bool} */
    public function bagLoad(Character $fairy, Collection $effects): array
    {
        $weight = (int) $this->entries([$fairy->id])->sum(DB::raw('bag.quantity * i.unit_weight'));

        return $this->loadStatus($fairy, $effects, $weight);
    }

    /** 重量は荷物のある妖精だけを集計し、空でも装備補正込みの上限を返す。 */
    public function appendMenuStatus(Characters $characters): void
    {
        $loaded = $characters->where('has_bag_items', true);
        $weights = $loaded->isEmpty() ? collect() : $this->entries($loaded->modelKeys())->groupBy('bag.character_id')
            ->selectRaw('bag.character_id, SUM(bag.quantity * i.unit_weight) AS weight')
            ->pluck('weight', 'character_id');
        // セット効果も妖精ごとの追加問い合わせなしで計算する。
        $characters->load(['equippedItems.equipmentDefinition.effects', 'equippedItems.equipmentDefinition.weaponType.effects', 'equippedItems.equipmentDefinition.equipmentSet.effects']);
        foreach ($characters as $fairy) {
            $effects = WeaponEffects::active($fairy, $fairy->equippedItems);
            $fairy->unsetRelation('equippedItems');
            $status = $this->loadStatus($fairy, $effects, (int) $weights->get($fairy->id, 0));
            $fairy->setAttribute('bag_weight', $status['weight']);
            $fairy->setAttribute('bag_capacity', $status['capacity']);
            $fairy->setAttribute('bag_full', $status['full']);
        }
    }

    private function loadStatus(Character $fairy, Collection $effects, int $weight): array
    {
        $baseCapacity = 100 + 3 * ($fairy->level - 1);
        $capacity = WeaponEffects::count($effects, 'bag_capacity', $baseCapacity);

        return ['weight' => $weight, 'capacity' => $capacity, 'full' => $weight >= $capacity];
    }

    public function contents(Character $fairy): Collection
    {
        return $this->entries([$fairy->id])->join('item_categories as c', 'c.id', '=', 'i.category_id')
            ->orderBy('i.id')->orderBy('bag.instance_id')
            ->get(['i.id as item_id', 'i.code', 'i.name', 'i.unit_weight', 'i.rarity', 'c.code as category',
                'bag.quantity', 'bag.instance_id']);
    }
}

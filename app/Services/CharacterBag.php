<?php

namespace App\Services;

use App\Models\Character;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class CharacterBag
{
    private function entries(Character $fairy): Builder
    {
        $stacks = DB::table('character_items')->where('character_id', $fairy->id)
            ->selectRaw('item_id, quantity, NULL AS instance_id');
        $equipment = DB::table('equipment_instances')->where('carrier_id', $fairy->id)
            ->selectRaw('item_id, 1 AS quantity, id AS instance_id');

        return DB::query()->fromSub($stacks->unionAll($equipment), 'bag')->join('items as i', 'i.id', '=', 'bag.item_id');
    }

    /** @return array{weight: int, capacity: int, full: bool} */
    public function bagLoad(Character $fairy, Collection $effects): array
    {
        $weight = (int) $this->entries($fairy)->sum(DB::raw('bag.quantity * i.unit_weight'));
        $baseCapacity = 100 + 3 * ($fairy->level - 1);
        $capacity = WeaponEffects::count($effects, 'bag_capacity', $baseCapacity);

        return ['weight' => $weight, 'capacity' => $capacity, 'full' => $weight >= $capacity];
    }

    public function contents(Character $fairy): Collection
    {
        return $this->entries($fairy)->join('item_categories as c', 'c.id', '=', 'i.category_id')
            ->orderBy('i.id')->orderBy('bag.instance_id')
            ->get(['i.id as item_id', 'i.code', 'i.name', 'i.unit_weight', 'i.rarity', 'c.code as category',
                'bag.quantity', 'bag.instance_id']);
    }
}

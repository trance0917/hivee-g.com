<?php

namespace App\Services;

use App\Models\Character;
use App\Models\EquipmentDefinition;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class CharacterWeapons
{
    private function atHome(User $owner, Character $fairy): bool
    {
        return $owner->village_id !== null && (int) $fairy->village_id === $owner->village_id
            && $fairy->destination_village_id === null;
    }

    public function options(User $owner, Character $fairy, WarehouseCrafting $crafting): array
    {
        $equipped = DB::table('character_equipment')->where(['character_id' => $fairy->id, 'slot_code' => 'weapon'])->value('item_id');
        $weapons = EquipmentDefinition::query()->where('slot_code', 'weapon')->whereNotNull('weapon_type_code')
            ->with(['item', 'effects', 'weaponType.effects'])
            ->leftJoin('user_items as stock', fn ($join) => $join->on('stock.item_id', '=', 'equipment_definitions.item_id')
                ->where('stock.user_id', $owner->id))
            ->where(fn ($query) => $query->where('stock.quantity', '>', 0)->orWhere('equipment_definitions.item_id', $equipped))
            ->orderBy('equipment_definitions.item_id')->get(['equipment_definitions.*', 'stock.quantity'])
            ->map(fn ($d) => ['id' => $d->item_id, 'code' => $d->item->code, 'name' => $d->item->name,
                'quantity' => (int) $d->quantity, 'weapon' => WeaponEffects::describe($d)]);
        return [
            'at_home' => $this->atHome($owner, $fairy), 'specialty' => $fairy->specialty->value, 'equipped_id' => $equipped,
            'weapons' => $weapons, 'recipes' => $crafting->recipes($owner->id),
            'carried' => (int) DB::table('character_items')->where('character_id', $fairy->id)->sum('quantity'),
        ];
    }

    /** 出発・収穫・別タブの付け替えと競合しても、同じ在庫を2体に渡さない。 */
    public function change(int $ownerId, int $fairyId, ?int $previous, ?int $next): void
    {
        DB::transaction(function () use ($ownerId, $fairyId, $previous, $next) {
            $owner = User::query()->lockForUpdate()->findOrFail($ownerId);
            $fairy = $owner->characters()->lockForUpdate()->findOrFail($fairyId);
            abort_unless($this->atHome($owner, $fairy), 409, '武器を変更できるのは所属村に駐屯しているときだけです。');
            $slot = DB::table('character_equipment')->where(['character_id' => $fairyId, 'slot_code' => 'weapon']);
            $old = $slot->value('item_id');
            if ($old === $next) {
                return;
            }
            abort_unless($old === $previous, 409, '装備が変わりました。現在の武器を確認してください。');
            if ($next !== null) {
                abort_unless(EquipmentDefinition::query()->whereKey($next)->where('slot_code', 'weapon')
                    ->whereNotNull('weapon_type_code')->exists(), 422, '武器を選択してください。');
                WarehouseStock::change($ownerId, $next, -1);
            }
            if ($old !== null) {
                $slot->delete();
                // 解除・付け替えは満杯でも旧装備を全量返す。
                WarehouseStock::change($ownerId, $old, 1);
            }
            if ($next !== null) {
                DB::table('character_equipment')->insert(['character_id' => $fairyId, 'slot_code' => 'weapon', 'item_id' => $next]);
            }
        }, 3);
    }

    public function unload(int $ownerId, int $fairyId): void
    {
        DB::transaction(function () use ($ownerId, $fairyId) {
            $owner = User::query()->lockForUpdate()->findOrFail($ownerId);
            $fairy = $owner->characters()->lockForUpdate()->findOrFail($fairyId);
            abort_unless($this->atHome($owner, $fairy), 409, '荷下ろしするには所属村へ帰還してください。');
            $bag = DB::table('character_items')->where('character_id', $fairyId);
            foreach ($bag->orderBy('item_id')->lockForUpdate()->get() as $stack) {
                WarehouseStock::change($ownerId, $stack->item_id, $stack->quantity);
            }
            // ドロップした武器も通常の荷物と同じ。倉庫上限を超えても失わない。
            DB::table('character_items')->where('character_id', $fairyId)->delete();
        }, 3);
    }
}

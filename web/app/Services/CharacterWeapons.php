<?php

namespace App\Services;

use App\Models\Character;
use App\Models\EquipmentDefinition;
use App\Models\EquipmentInstance;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class CharacterWeapons
{
    private function atHome(User $owner, Character $fairy): bool
    {
        return $owner->village_id !== null && (int) $fairy->village_id === $owner->village_id
            // 討伐中の装備・バッグは確定時まで固定。
            && !$fairy->boss_sortie_id && $fairy->destination_village_id === null && !$fairy->harvest_expedition_id;
    }

    public function options(User $owner, Character $fairy, WarehouseCrafting $crafting): array
    {
        $slot = DB::table('character_equipment')->where(['character_id' => $fairy->id, 'slot_code' => 'weapon'])->first();
        $copies = EquipmentInstance::where('user_id', $owner->id)->whereNull('carrier_id')
            ->where(function ($q) use ($slot) {
                $q->whereNull('equipment_id');
                if ($slot) {
                    $q->orWhere('equipment_id', $slot->id);
                }
            })->orderBy('item_id')->orderBy('id')->get();
        $definitions = EquipmentDefinition::query()->whereIn('item_id', $copies->pluck('item_id'))
            ->where('slot_code', 'weapon')->whereNotNull('weapon_type_code')->with(['item', 'effects', 'weaponType.effects'])
            ->get()->keyBy('item_id');
        $weapons = $copies->filter(fn ($copy) => $definitions->has($copy->item_id))->map(function ($copy) use ($definitions) {
            $d = $definitions[$copy->item_id];
            return ['id' => $d->item_id, 'instance_id' => $copy->id, 'code' => $d->item->code, 'name' => $d->item->name,
                'quantity' => $copy->equipment_id === null ? 1 : 0, 'weapon' => WeaponEffects::describe($d)];
        })->values();
        return [
            'at_home' => $this->atHome($owner, $fairy), 'specialty' => $fairy->specialty->value, 'equipped_id' => $slot?->item_id,
            'equipped_instance_id' => $slot ? $copies->firstWhere('equipment_id', $slot->id)?->id : null,
            'weapons' => $weapons, 'recipes' => $crafting->recipes($owner->id),
            'carried' => (int) DB::table('character_items')->where('character_id', $fairy->id)->sum('quantity') + EquipmentInstance::where('carrier_id', $fairy->id)->count(),
        ];
    }

    /** 出発・収穫・別タブの付け替えと競合しても、同じ在庫を2体に渡さない。 */
    public function change(int $ownerId, int $fairyId, ?int $previous, ?int $next, ?int $previousCopy = null, ?int $nextCopy = null, bool $exact = false): void
    {
        DB::transaction(function () use ($ownerId, $fairyId, $previous, $next, $previousCopy, $nextCopy, $exact) {
            $owner = User::query()->lockForUpdate()->findOrFail($ownerId);
            $fairy = $owner->characters()->lockForUpdate()->findOrFail($fairyId);
            abort_unless($this->atHome($owner, $fairy), 409, '武器を変更できるのは所属村に駐屯しているときだけです。');
            $slot = DB::table('character_equipment')->where(['character_id' => $fairyId, 'slot_code' => 'weapon']);
            $worn = $slot->first();
            $old = $worn?->item_id;
            $oldCopy = $worn ? EquipmentInstance::where('equipment_id', $worn->id)->sole()->id : null;
            if ($old === $next && (!$exact || $oldCopy === $nextCopy)) {
                return;
            }
            abort_unless($old === $previous && (!$exact || $oldCopy === $previousCopy), 409, '装備が変わりました。現在の武器を確認してください。');
            if ($next !== null) {
                abort_unless(EquipmentDefinition::query()->whereKey($next)->where('slot_code', 'weapon')
                    ->whereNotNull('weapon_type_code')->exists(), 422, '武器を選択してください。');
                $available = EquipmentInstance::stored($ownerId)->where('item_id', $next);
                if ($exact) {
                    $available->whereKey($nextCopy);
                }
                $copy = $available->orderBy('id')->lockForUpdate()->first();
                abort_unless($copy, 409, '選んだ武器は倉庫にありません。');
            }
            if ($old !== null) {
                // 部位行の削除で現物の equipment_id が NULL に戻る。同じ個体を満杯でも返却する。
                $slot->delete();
            }
            if ($next !== null) {
                $copy->equipment_id = DB::table('character_equipment')->insertGetId(['character_id' => $fairyId, 'slot_code' => 'weapon', 'item_id' => $next]);
                $copy->save();
            }
        }, 3);
    }

    public function unload(int $ownerId, int $fairyId): void
    {
        DB::transaction(function () use ($ownerId, $fairyId) {
            $owner = User::query()->lockForUpdate()->findOrFail($ownerId);
            $fairy = $owner->characters()->lockForUpdate()->findOrFail($fairyId);
            abort_unless($this->atHome($owner, $fairy), 409, '荷下ろしするには所属村へ帰還してください。');
            WarehouseStock::unload($ownerId, $fairyId);
        }, 3);
    }
}

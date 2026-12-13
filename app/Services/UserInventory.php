<?php

namespace App\Services;

use App\Models\EquipmentDefinition;
use App\Models\EquipmentInstance;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class UserInventory
{
    public function contents(int $owner, bool $usageOnly = false): array
    {
        // 同じ読み取りトランザクション内に一覧とゲージを揃える。
        return DB::transaction(function () use ($owner, $usageOnly) {
            // トップパネルの警告だけなら品目や装備の明細は読み込まない。
            $usage = ['used' => WarehouseStock::used($owner), 'capacity' => WarehouseStock::capacity($owner)];
            if ($usageOnly) {
                return $usage;
            }
            $stacks = DB::table('user_items as s')->join('items as i', 'i.id', '=', 's.item_id')
                ->join('item_categories as c', 'c.id', '=', 'i.category_id')
                ->where('s.user_id', $owner)->where('s.quantity', '>', 0)
                ->orderByRaw("CASE WHEN i.code = 'arca' THEN 0 ELSE 1 END")->orderBy('s.id')
                ->get(['i.id as item_id', 'i.code', 'i.name', 'i.description', 'i.rarity', 'c.code as category', 's.quantity',
                    DB::raw("CASE WHEN i.is_discardable AND i.code <> 'arca' AND s.quantity > s.reserved_quantity THEN s.quantity - s.reserved_quantity ELSE 0 END AS discardable_quantity")]);
            $effects = DB::table('consumable_effects')->whereIn('item_id', $stacks->pluck('item_id'))
                ->whereIn('effect_code', ['warehouse_capacity', 'village_transfer_reset'])->where('value', '>', 0)->get()->keyBy('item_id');
            $user = User::findOrFail($owner);
            $rows = $stacks->map(function ($row) use ($effects, $user) {
                $effect = $effects->get($row->item_id);
                $row->key = 'stack-'.$row->item_id;
                $row->quantity = (string) $row->quantity; // BIGINTのアルカをJavaScriptで丸めない。
                $row->discardable_quantity = (string) $row->discardable_quantity;
                $row->use_effect = $effect && in_array($row->category, ['consumable', 'other'], true)
                    ? ['amount' => (int) $effect->value, 'seconds' => $effect->duration_seconds] : null;
                if ($row->use_effect && $effect->effect_code === 'village_transfer_reset') {
                    $row->use_effect = $user->village_transfer_available_at?->isFuture()
                        ? $row->use_effect + ['code' => $effect->effect_code, 'transfer' => $user->village_transfer_token]
                        : null;
                }
                return $row;
            });
            $gear = DB::table('equipment_instances as s')->join('items as i', 'i.id', '=', 's.item_id')
                ->leftJoin('character_equipment as e', 'e.id', '=', 's.equipment_id')
                ->leftJoin('characters as f', 'f.id', '=', 'e.character_id')
                ->where('s.user_id', $owner)->whereNull('s.carrier_id')->orderBy('s.item_id')->orderBy('s.id')
                ->get(['s.id', 's.item_id', 'i.code', 'i.name', 'i.rarity', 'i.description', 'f.name as wearer',
                    DB::raw("CASE WHEN i.is_discardable AND i.code <> 'arca' AND s.equipment_id IS NULL THEN 1 ELSE 0 END AS discardable_quantity")]);
            $weapons = EquipmentDefinition::query()->whereIn('item_id', $gear->pluck('item_id'))
                ->whereNotNull('weapon_type_code')->with(['effects', 'weaponType.effects'])->get()->keyBy('item_id');
            foreach ($gear as $copy) {
                $copy->key = 'gear-'.$copy->id;
                $copy->quantity = '1';
                $copy->discardable_quantity = (string) $copy->discardable_quantity;
                $copy->category = 'equipment';
                $weapon = $weapons->get($copy->item_id);
                $copy->weapon = $weapon ? WeaponEffects::describe($weapon) : null;
                $rows->push($copy);
            }
            return ['items' => $rows->values()] + $usage;
        });
    }

    public function discard(int $owner, int $itemId, ?int $instanceId, int $quantity, string $reference): void
    {
        DB::transaction(function () use ($owner, $itemId, $instanceId, $quantity, $reference) {
            User::query()->lockForUpdate()->findOrFail($owner);
            $receipt = DB::table('inventory_discards')->where(['user_id' => $owner, 'reference' => $reference])->first();
            if ($receipt) {
                abort_unless((int) $receipt->item_id === $itemId && (int) $receipt->quantity === $quantity
                    && (string) $receipt->instance_id === (string) $instanceId, 409, '別の廃棄操作の受付番号です。');
                return;
            }

            $item = Item::sharedLock()->findOrFail($itemId);
            abort_unless($item->is_discardable && $item->code !== 'arca', 422, 'このアイテムは捨てられません。');
            if (WarehouseStock::isEquipment($itemId)) {
                abort_unless($instanceId !== null && $quantity === 1, 422, '捨てる装備を1点選んでください。');
                $removed = EquipmentInstance::stored($owner)->whereKey($instanceId)->where('item_id', $itemId)->delete();
                abort_unless($removed === 1, 409, '選択した装備は倉庫にありません。');
            } else {
                abort_if($instanceId !== null, 422, 'この品目に装備の個体は指定できません。');
                WarehouseStock::change($owner, $itemId, -$quantity);
            }
            DB::table('inventory_discards')->insert(['user_id' => $owner, 'reference' => $reference, 'item_id' => $itemId,
                'instance_id' => $instanceId, 'quantity' => $quantity, 'discarded_at' => now()]);
        }, 3);
    }

    public function useItem(int $owner, int $item, string $reference, ?array $expectedEffect = null): void
    {
        DB::transaction(function () use ($owner, $item, $reference, $expectedEffect) {
            $user = User::query()->lockForUpdate()->findOrFail($owner);
            $receipt = DB::table('inventory_uses')->where(['user_id' => $owner, 'reference' => $reference])->first();
            if ($receipt) {
                abort_unless((int) $receipt->item_id === $item, 409, '別の使用操作の受付番号です。');
                return;
            }
            $effect = DB::table('consumable_effects as e')->join('items as i', 'i.id', '=', 'e.item_id')
                ->join('item_categories as c', 'c.id', '=', 'i.category_id')->whereIn('c.code', ['consumable', 'other'])
                ->where('e.item_id', $item)->whereIn('e.effect_code', ['warehouse_capacity', 'village_transfer_reset'])->where('e.value', '>', 0)
                ->sharedLock()->first(['e.effect_code', 'e.value', 'e.duration_seconds']);
            abort_unless($effect && ($effect->duration_seconds === null || $effect->duration_seconds > 0), 422, 'この品はここでは使えません。');
            // 確認画面を開いている間にマスタが変わった場合は消費前に選び直してもらう。
            if ($expectedEffect !== null) {
                abort_if(($expectedEffect['code'] ?? 'warehouse_capacity') !== $effect->effect_code
                    || (int) $expectedEffect['amount'] !== (int) $effect->value
                    || (string) $expectedEffect['seconds'] !== (string) $effect->duration_seconds,
                    409, 'アイテムの効果が変わりました。最新の内容を確認してください。');
            }
            if ($effect->effect_code === 'village_transfer_reset') {
                abort_unless($user->village_transfer_available_at?->isFuture(), 409, 'このチケットは村の移籍制限中にだけ使用できます。');
                abort_unless(($expectedEffect['transfer'] ?? null) === $user->village_transfer_token, 409, '前回の移籍後に状況が変わりました。確認し直してください。');
                $user->village_transfer_available_at = null;
                $user->save();
            }
            WarehouseStock::change($owner, $item, -1);
            $now = now();
            $expires = $effect->duration_seconds === null ? null : $now->copy()->addSeconds((int) $effect->duration_seconds);
            DB::table('inventory_uses')->insert(['user_id' => $owner, 'reference' => $reference, 'item_id' => $item,
                'effect_code' => $effect->effect_code, 'value' => $effect->value, 'used_at' => $now, 'expires_at' => $expires]);
            if ($effect->effect_code === 'warehouse_capacity' && $expires === null) {
                DB::table('user_inventory_expansions')->insert(['user_id' => $owner, 'added_quantity' => $effect->value,
                    'source_type' => 'item', 'grant_key' => 'inventory-use-'.$owner.'-'.$reference, 'granted_at' => $now]);
            }
        }, 3);
    }
}

<?php

namespace App\Services;

use App\Models\EquipmentInstance;
use Illuminate\Support\Facades\DB;

final class WarehouseStock
{
    /** 呼び出し元は取得・返却・製作を通して同じユーザー行を先にロックする。 */
    public static function change(int $userId, int $itemId, int $delta): void
    {
        if ($delta > 0) {
            // 入手の事実だけを記録。村独自品の購入や製作は図鑑を解禁するが収穫数を増やさない。
            DB::table('user_harvest_collection')->insertOrIgnore(['user_id' => $userId, 'item_id' => $itemId]);
        }
        if (self::isEquipment($itemId)) {
            if ($delta > 0) {
                EquipmentInstance::grant($userId, $itemId, $delta);
            } elseif ($delta < 0) {
                $ids = EquipmentInstance::stored($userId)->where('item_id', $itemId)->orderBy('id')
                    ->limit(-$delta)->lockForUpdate()->pluck('id');
                abort_unless($ids->count() === -$delta, 409, '倉庫の装備が不足しています。');
                EquipmentInstance::destroy($ids);
            }
            return;
        }
        $key = ['user_id' => $userId, 'item_id' => $itemId];
        $stock = DB::table('user_items')->where($key);
        if ($delta > 0) {
            // 加算はDB側で行い、BIGINTのアルカを浮動小数点へ変換しない。
            if (!$stock->increment('quantity', $delta)) {
                DB::table('user_items')->insert($key + ['quantity' => $delta]);
            }
        } elseif ($delta < 0) {
            $row = (clone $stock)->lockForUpdate()->first();
            abort_if(!$row || (($row->reserved_quantity ?? 0) > 0 && $row->quantity - $row->reserved_quantity < -$delta), 409, '使用できる在庫が不足しています。');
            abort_unless($stock->where('quantity', '>=', -$delta)->decrement('quantity', -$delta), 409, '倉庫の在庫が不足しています。');
            DB::table('user_items')->where($key)->where('quantity', 0)->delete();
        }
    }

    /** 所有者・妖精をロックした取引内で全量を移す。倉庫の空きに関係なく装備の個体IDも保持する。 */
    public static function unload(int $ownerId, int $fairyId): void
    {
        $bag = DB::table('character_items')->where('character_id', $fairyId);
        foreach ((clone $bag)->orderBy('item_id')->lockForUpdate()->get() as $stack) {
            self::change($ownerId, $stack->item_id, $stack->quantity);
        }
        EquipmentInstance::where('user_id', $ownerId)->where('carrier_id', $fairyId)->update(['carrier_id' => null]);
        $bag->delete();
    }

    public static function isEquipment(int $itemId): bool
    {
        return DB::table('items as i')->join('item_categories as c', 'c.id', '=', 'i.category_id')
            ->where('i.id', $itemId)->where('c.code', 'equipment')->exists();
    }

    public static function used(int $owner): int
    {
        $stacked = DB::table('user_items as s')->join('items as i', 'i.id', '=', 's.item_id')
            ->where('s.user_id', $owner)->where('i.code', '<>', 'arca')->sum('s.quantity');
        return (int) $stacked + EquipmentInstance::stored($owner)->count();
    }

    public static function capacity(int $userId): int
    {
        return 200 + (int) DB::table('user_inventory_expansions')->where('user_id', $userId)->sum('added_quantity')
            + (int) DB::table('inventory_uses')->where('user_id', $userId)->where('effect_code', 'warehouse_capacity')
                ->where('expires_at', '>', now())->sum('value');
    }
}

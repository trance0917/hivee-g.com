<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class WarehouseStock
{
    /** 呼び出し元は取得・返却・製作を通して同じユーザー行を先にロックする。 */
    public static function change(int $userId, int $itemId, int $delta): void
    {
        $key = ['user_id' => $userId, 'item_id' => $itemId];
        $stock = DB::table('user_items')->where($key);
        $next = (int) $stock->value('quantity') + $delta;
        abort_if($next < 0, 409, '倉庫の在庫が不足しています。');
        if ($next === 0) {
            $stock->delete();
        } else {
            DB::table('user_items')->updateOrInsert($key, ['quantity' => $next]);
        }
    }

    public static function capacity(int $userId): int
    {
        return 200 + (int) DB::table('user_inventory_expansions')->where('user_id', $userId)->sum('added_quantity');
    }
}

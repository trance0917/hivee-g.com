<?php

namespace App\Services;

use App\Models\HarvestExpedition;
use App\Models\HarvestExpeditionMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class ExpeditionSupplies
{
    public static function inventory(int $owner)
    {
        return DB::table('user_items as s')->join('items as i', 'i.id', '=', 's.item_id')
            ->join('consumable_effects as e', 'e.item_id', '=', 'i.id')
            ->whereIn('e.effect_code', ['additional_harvest_draws', 'expedition_exp_percent'])
            ->where('s.user_id', $owner)->whereColumn('s.quantity', '>', 's.reserved_quantity')
            ->orderBy('e.effect_code')->orderBy('e.value')
            ->get(['i.id', 'i.code', 'i.name', 'i.rarity', 'e.effect_code as effect', 'e.value', DB::raw('(s.quantity - s.reserved_quantity) as available')]);
    }

    /** 所有者・遠征をロックした受付処理から呼ぶ。予約中も倉庫容量は占有する。 */
    public static function reserve(HarvestExpedition $trip, int $owner, array $requested): array
    {
        $inventory = self::inventory($owner)->keyBy('id');
        $rows = [];
        $bells = 0;
        $nectars = $trip->members()->get()->pluck('supplies')->collapse()->where('effect', 'expedition_exp_percent')->sum('quantity');
        foreach ($requested as $entry) {
            $item = $inventory->get($entry['item_id']);
            $qty = (int) $entry['quantity'];
            abort_unless($item && $qty > 0 && $qty <= $item->available, 409, '持ち込み品の在庫が不足しています。');
            if ($item->effect === 'additional_harvest_draws') {
                $bells += $item->value * $qty;
            } else {
                $nectars += $qty;
            }
            $rows[] = ['item_id' => $item->id, 'code' => $item->code, 'name' => $item->name,
                'effect' => $item->effect, 'value' => (int) $item->value, 'quantity' => $qty];
            $reserved = DB::table('user_items')->where(['user_id' => $owner, 'item_id' => $item->id])
                ->whereRaw('quantity >= reserved_quantity + ?', [$qty])->increment('reserved_quantity', $qty);
            abort_unless($reserved, 409, '使用できる在庫が変わりました。');
        }
        abort_if($bells > 3, 422, '鈴の効果は妖精1体につき＋3回までです。');
        abort_if($nectars > 1, 409, '花蜜は遠征全体で1個までです。');

        return $rows;
    }

    public static function release(HarvestExpeditionMember $member, bool $consume): void
    {
        User::withTrashed()->whereKey($member->user_id)->lockForUpdate()->firstOrFail();
        foreach ($member->supplies as $s) {
            $stock = DB::table('user_items')->where(['user_id' => $member->user_id, 'item_id' => $s['item_id']]);
            abort_unless($stock->where('reserved_quantity', '>=', $s['quantity'])->decrement('reserved_quantity', $s['quantity']), 409, '持ち込み品の予約を確認できません。');
            if ($consume) {
                WarehouseStock::change($member->user_id, $s['item_id'], -$s['quantity']);
            }
        }
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $eligible = DB::table('items')->pluck('id', 'code')->all();
        $ids = array_flip($eligible);
        DB::table('users')->select('id')->chunkById(200, function ($users) use ($eligible, $ids) {
            foreach ($users as $user) {
                DB::transaction(function () use ($user, $eligible, $ids) {
                    if (!DB::table('users')->where('id', $user->id)->lockForUpdate()->first('id')) {
                        return;
                    }
                    $totals = [];
                    $unique = [];
                    // 所持・消費・購入の証跡は解禁だけに使う。所持数量から収穫数を推測しない。
                    foreach (['user_items', 'equipment_instances', 'inventory_discards', 'inventory_uses', 'craft_receipts'] as $table) {
                        foreach (DB::table($table)->where('user_id', $user->id)->distinct()->pluck('item_id') as $id) {
                            $totals[$id] = 0;
                        }
                    }
                    foreach (DB::table('character_items as b')->join('characters as c', 'c.id', '=', 'b.character_id')
                        ->where('c.user_id', $user->id)->distinct()->pluck('b.item_id') as $id) {
                        $totals[$id] = 0;
                    }
                    foreach (DB::table('login_bonus_claims')->where('user_id', $user->id)->lazyById() as $claim) {
                        foreach (json_decode($claim->rewards, true, flags: JSON_THROW_ON_ERROR) as $line) {
                            $totals[$line['id']] = 0;
                        }
                    }
                    foreach (DB::table('shop_orders')->where('user_id', $user->id)->where('status', 'completed')
                        ->whereIn('kind', ['item', 'bulk', 'bundle', 'gacha'])->lazyById() as $order) {
                        $obtained = match ($order->kind) {
                            'bundle' => array_column(json_decode($order->bundle_details, true, flags: JSON_THROW_ON_ERROR)['contents'], 'id'),
                            'gacha' => json_decode($order->gacha_details, true, flags: JSON_THROW_ON_ERROR)['wins'],
                            default => [$eligible[$order->product_code] ?? 0],
                        };
                        foreach ($obtained as $id) {
                            $totals[$id] = 0;
                        }
                    }
                    $members = DB::table('harvest_expedition_members as m')->join('harvest_expeditions as e', 'e.id', '=', 'm.expedition_id')
                        ->where('m.user_id', $user->id)->where(fn ($q) => $q->whereNotNull('m.settled_at')->orWhere('e.state', 'done'))
                        ->select('m.id', 'm.rewards')->lazyById(500, 'm.id', 'id');
                    foreach ($members as $member) {
                        foreach (json_decode($member->rewards ?? '[]', true, flags: JSON_THROW_ON_ERROR) as $line) {
                            $id = $line['item_id'] ?? ($eligible[$line['code']] ?? null);
                            if (!isset($ids[$id])) {
                                continue;
                            }
                            $totals[$id] = ($totals[$id] ?? 0) + $line['quantity'];
                            if ($line['village_bonus'] ?? false) {
                                $unique[$id] = true;
                            }
                        }
                    }
                    $legacy = DB::table('character_harvests as h')->join('characters as c', 'c.id', '=', 'h.character_id')
                        ->where('c.user_id', $user->id)->select('h.id', 'h.rewards')->lazyById(500, 'h.id', 'id');
                    foreach ($legacy as $event) {
                        foreach (json_decode($event->rewards, true, flags: JSON_THROW_ON_ERROR) as $line) {
                            $id = $eligible[$line['code']] ?? null;
                            if (!$id) {
                                continue;
                            }
                            $totals[$id] = ($totals[$id] ?? 0) + $line['quantity'];
                            if ($line['village_bonus'] ?? false) {
                                $unique[$id] = true;
                            }
                        }
                    }
                    $rows = [];
                    foreach ($totals as $item => $quantity) {
                        if (isset($ids[$item])) {
                            $rows[] = ['user_id' => $user->id, 'item_id' => $item, 'harvested_quantity' => $quantity];
                        }
                    }
                    DB::table('items')->whereIn('id', array_keys($unique))->where('is_village_collectible', false)->update(['is_village_collectible' => true]);
                    foreach (array_chunk($rows, 200) as $chunk) {
                        DB::table('user_harvest_collection')->upsert($chunk, ['user_id', 'item_id'], ['harvested_quantity']);
                    }
                }, 5);
            }
        });
    }

    public function down(): void
    {
        // 新規帰着分と合算済みの件数は保持する。図鑑自体の撤去は作成migrationで行う。
    }
};

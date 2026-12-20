<?php

namespace App\Services;

use App\Enums\VillageDropSource;
use App\Models\Item;
use Illuminate\Support\Facades\DB;

final class VillageSpecialDrops
{
    /**
     * 村の確定率ではずれを含めて1回抽選し、当たった枠内の残存在庫から重み付きで1点選ぶ。
     * 報酬確定と同一のトランザクション内で、管理画面と同じく抽選設定、配置IDの順にロックする。
     *
     * @return array{Item, 'normal'|'rare'}|null
     */
    public static function draw(int $villageId, VillageDropSource $source): ?array
    {
        $table = DB::table($source->ratesTable())->where('village_id', $villageId)->lockForUpdate()->first();
        if (! $table) {
            return null;
        }
        $roll = random_int(1, 10000);
        if ($roll > $table->normal_rate_bps + $table->rare_rate_bps) {
            return null;
        }
        $rarity = $roll <= $table->normal_rate_bps ? 'normal' : 'rare';
        $pool = DB::table($source->itemsTable())->where(['village_id' => $villageId, 'rarity' => $rarity])
            ->where('remaining_quantity', '>', 0)->orderBy('id')->lockForUpdate()->get();
        if ($pool->isEmpty()) {
            // 品切れの当選分ははずれ。他の枠や別の収穫方法の在庫へ振り替えない。
            return null;
        }
        $ticket = random_int(1, (int) $pool->sum('weight'));
        foreach ($pool as $candidate) {
            $ticket -= $candidate->weight;
            if ($ticket <= 0) {
                DB::table($source->itemsTable())->where('id', $candidate->id)->decrement('remaining_quantity');

                return [Item::findOrFail($candidate->item_id), $rarity];
            }
        }
        throw new \LogicException('村の限定品の抽選範囲が一致しません。');
    }
}

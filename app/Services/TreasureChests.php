<?php

namespace App\Services;

use App\Models\Item;
use Illuminate\Support\Facades\DB;

final class TreasureChests
{
    /** 管理画面から位置を指定させず、編集中に発見された場合も最新の位置を優先する。 */
    public function save(?int $id, array $data): void
    {
        DB::transaction(function () use ($id, $data) {
            $current = $id ? DB::table('treasure_chests')->where('id', $id)->lockForUpdate()->first() : null;
            abort_if($id && ! $current, 404);
            $cells = DB::table('villages')->whereIn('hex_id', $data['cells'])->pluck('id');
            abort_unless($cells->count() >= 2 && $cells->count() === count($data['cells']), 422, '登録済みの異なるマスを2つ以上選んでください。');
            $values = [
                'name' => $data['name'], 'item_id' => $data['item_id'], 'quantity' => $data['quantity'],
                'enabled' => $data['enabled'], 'updated_at' => now(),
                'village_id' => $current && $cells->contains($current->village_id) ? $current->village_id : $cells->random(),
            ];
            if ($current) {
                DB::table('treasure_chests')->where('id', $id)->update($values);
                DB::table('treasure_cells')->where('chest_id', $id)->delete();
            } else {
                $id = DB::table('treasure_chests')->insertGetId($values + ['created_at' => now()]);
            }
            DB::table('treasure_cells')->insert($cells->map(fn ($v) => ['chest_id' => $id, 'village_id' => $v])->all());
        }, 3);
    }

    /** 遠征またはGPSの収穫確定と同じトランザクション内で、現在地を再検査してから移す。 */
    public function findAt(int $village, int $owner, string $source): array
    {
        if (! DB::transactionLevel()) {
            throw new \LogicException('宝箱の移動には収穫処理のトランザクションが必要です。');
        }
        $here = DB::table('treasure_chests')->where(['enabled' => true, 'village_id' => $village]);
        // 空マスへのアクセスで範囲ロックを取らない。重なった別々の箱はID順で確定する。
        $ids = (clone $here)->orderBy('id')->pluck('id');
        if ($ids->isEmpty()) {
            return [];
        }
        $boxes = $here->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
        $items = Item::with('category')->whereIn('id', $boxes->pluck('item_id'))->get()->keyBy('id');
        $rewards = [];
        foreach ($boxes as $box) {
            $next = DB::table('treasure_cells')->where('chest_id', $box->id)->where('village_id', '<>', $village)
                ->sharedLock()->pluck('village_id')->random();
            DB::table('treasure_finds')->insert([
                'chest_id' => $box->id, 'generation' => $box->generation, 'village_id' => $village, 'user_id' => $owner,
                'item_id' => $box->item_id, 'quantity' => $box->quantity, 'source' => $source, 'created_at' => now(),
            ]);
            DB::table('treasure_chests')->where('id', $box->id)->update([
                'village_id' => $next, 'generation' => $box->generation + 1, 'updated_at' => now(),
            ]);
            $item = $items[$box->item_id];
            $rewards[] = ['treasure' => $box->name, 'item_id' => $item->id, 'code' => $item->code, 'name' => $item->name,
                'category' => $item->category->code, 'rarity' => $item->rarity, 'quantity' => $box->quantity,
                'village_bonus' => false, 'mastery_bonus' => null];
        }

        return $rewards;
    }
}

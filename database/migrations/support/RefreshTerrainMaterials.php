<?php

namespace Database\Migrations\Support;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** 差分ごとに当時の新旧対応表を読み、枠を移動した品も全地形の更新後の状態で照合する。 */
abstract class RefreshTerrainMaterials extends Migration
{
    abstract protected function changes(): array;

    public function up(): void
    {
        $this->refreshMaterials('before', 'after');
    }

    public function down(): void
    {
        $this->refreshMaterials('after', 'before');
    }

    private function refreshMaterials(string $from, string $to): void
    {
        $changes = $this->changes();

        DB::transaction(function () use ($changes, $from, $to): void {
            // 変更対象外の地形とも照合する。村独自の設定とボス報酬はこの一覧に含めない。
            $slots = DB::table('terrain_harvest_items as h')
                ->join('items as i', 'i.id', '=', 'h.item_id')
                ->join('item_categories as c', 'c.id', '=', 'i.category_id')
                ->orderBy('h.id')->lockForUpdate()
                ->get(['h.terrain_code', 'h.specialty', 'h.rarity', 'i.id', 'i.code', 'i.name', 'i.description', 'c.code as category']);

            // ワカメや深淵灯の真珠などの移動は両方の枠が変わった後の品名で判定する。
            $ids = $names = $updates = [];
            foreach ($slots as $slot) {
                $location = $slot->terrain_code.'/'.$slot->code;
                if (isset($ids[$slot->id])) {
                    throw new RuntimeException("地形収穫品のID {$slot->id} が重複しています（{$ids[$slot->id]}、{$location}）。");
                }
                $ids[$slot->id] = $location;

                if (isset($changes[$slot->code])) {
                    $change = $changes[$slot->code];
                    unset($changes[$slot->code]);
                    if ($slot->category !== 'harvest' || $slot->terrain_code !== $change['terrain_code']
                        || (string) $slot->specialty !== (string) $change['specialty'] || $slot->rarity !== $change['rarity']) {
                        throw new RuntimeException("地形収穫品 {$location} の分類または割り当てが差し替え定義と異なります。");
                    }
                    if (! in_array($slot->name, [$change[$from]['name'], $change[$to]['name']], true)) {
                        throw new RuntimeException("地形収穫品 {$location} の品名「{$slot->name}」が独自に変更されています。");
                    }

                    // 再実行時も巻き戻し時も独自の説明を保ち、所持数・図鑑が参照するIDと枠は変更しない。
                    foreach (['name', 'description'] as $field) {
                        if ($slot->$field === $change[$from][$field] && $slot->$field !== $change[$to][$field]) {
                            $updates[$slot->id][$field] = $change[$to][$field];
                        }
                    }
                }
                $name = trim($updates[$slot->id]['name'] ?? $slot->name);
                if (isset($names[$name])) {
                    throw new RuntimeException("地形収穫品「{$name}」が重複します（{$names[$name]}、{$location}）。");
                }
                $names[$name] = $location;
            }
            if ($changes) {
                throw new RuntimeException('地形収穫枠が見つかりません。対象コード '.implode('、', array_keys($changes)));
            }
            foreach ($updates as $id => $fields) {
                DB::table('items')->where('id', $id)->update($fields);
            }
        }, 3);
    }
}

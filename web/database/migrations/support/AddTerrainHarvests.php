<?php

namespace Database\Migrations\Support;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** 地形の追加ごとに対象の定義を分け、狩猟3枠・採集3枠・共通エピック1枠をまとめて登録する。 */
abstract class AddTerrainHarvests extends Migration
{
    final protected function registerTerrains(array $catalog): void
    {
        DB::transaction(function () use ($catalog): void {
            $category = DB::table('item_categories')->where('code', 'harvest')->sole()->id;
            $terrains = $items = $slots = [];
            foreach ($catalog as $code => $entry) {
                $terrain = $entry['terrain'];
                $terrains[$code] = [
                    'code' => $code, 'name' => $terrain['name'], 'movement_cost' => $terrain['movement_cost'],
                    'can_pass' => (int) $terrain['can_pass'], 'is_developable' => (int) $terrain['is_developable'],
                    'is_territory_eligible' => (int) $terrain['is_territory_eligible'], 'color' => $terrain['color'],
                    'sort_order' => $terrain['sort_order'], 'harvest_seconds' => $terrain['harvest_seconds'],
                ];

                // エピックだけ両系統共通の1枠。各品の表示グレードと抽選枠を同じ定義から作る。
                foreach (['hunter' => 1, 'gatherer' => 2, 'epic' => null] as $group => $specialty) {
                    $grades = $specialty === null ? ['epic'] : ['normal', 'rare', 'super_rare'];
                    foreach ($grades as $grade) {
                        $item = $specialty === null ? $entry['harvest']['epic'] : $entry['harvest'][$group][$grade];
                        $key = $item['code'];
                        if (! preg_match('/\A[a-z0-9_-]{1,64}\z/', $key) || isset($items[$key])
                            || ! is_int($item['weight']) || $item['weight'] < 1
                            || trim($item['name']) === '' || trim($item['description']) === '') {
                            throw new RuntimeException("地形 {$code} の {$group}/{$grade} の収穫品を確認してください。");
                        }
                        $items[$key] = [
                            'code' => $key, 'name' => $item['name'], 'description' => $item['description'],
                            'unit_weight' => $item['weight'], 'category_id' => $category, 'rarity' => $grade,
                        ];
                        $slots[$key] = ['terrain_code' => $code, 'specialty' => $specialty, 'rarity' => $grade];
                    }
                }
            }

            $this->insertMissing('terrains', $terrains, ['name', 'can_pass', 'is_developable', 'is_territory_eligible']);
            $this->insertMissing('items', $items, ['name', 'category_id', 'rarity']);

            // IDは環境ごとに異なる。既存の枠や他の地形への割当を上書きせず、食い違いは全体を戻す。
            $ids = DB::table('items')->whereIn('code', array_keys($items))->pluck('id', 'code');
            $pending = [];
            foreach ($slots as $key => $slot) {
                $pending[$ids[$key]] = ['item_id' => $ids[$key]] + $slot;
            }
            $existing = DB::table('terrain_harvest_items')->whereIn('terrain_code', array_keys($terrains))
                ->orWhereIn('item_id', $ids)->lockForUpdate()->get();
            foreach ($existing as $row) {
                $expected = $pending[$row->item_id] ?? null;
                if (! $expected || $row->terrain_code !== $expected['terrain_code'] || $row->rarity !== $expected['rarity']
                    || (string) $row->specialty !== (string) $expected['specialty']) {
                    throw new RuntimeException("地形 {$row->terrain_code} の収穫枠が既存の設定と競合しています。");
                }
                unset($pending[$row->item_id]);
            }
            if ($pending) {
                DB::table('terrain_harvest_items')->insert(array_values($pending));
            }
        }, 3);
    }

    private function insertMissing(string $table, array $rows, array $fields): void
    {
        // 再適用時は管理者が調整した滞在秒数・重量などを維持し、別の地形や品目に使われたコードは拒否する。
        $existing = DB::table($table)->whereIn('code', array_keys($rows))->lockForUpdate()->get();
        foreach ($existing as $row) {
            foreach ($fields as $field) {
                if (! isset($rows[$row->code]) || (string) $row->$field !== (string) $rows[$row->code][$field]) {
                    throw new RuntimeException("{$table} の既存コード {$row->code} が追加定義と競合しています。");
                }
            }
            unset($rows[$row->code]);
        }
        if ($rows) {
            DB::table($table)->insert(array_values($rows));
        }
    }

    public function down(): void
    {
        // 事前に取り込まれた地形やプレイヤーの所持品を巻き戻しで消さない。
        throw new RuntimeException('追加した地形・収穫品を廃止する場合は、マスと在庫の扱いを決めて差分移行してください。');
    }
}

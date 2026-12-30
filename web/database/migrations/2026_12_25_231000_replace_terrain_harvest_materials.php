<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->replaceMaterials('before', 'after');
    }

    public function down(): void
    {
        $this->replaceMaterials('after', 'before');
    }

    private function replaceMaterials(string $from, string $to): void
    {
        // 過去の初期登録データには手を入れず、この差分の新旧の表示内容と配置だけを固定する。
        $changes = json_decode(file_get_contents(database_path('data/2026_12_25_harvest_materials.json')), true, flags: JSON_THROW_ON_ERROR);
        if (count($changes) !== 33) {
            throw new RuntimeException('差し替える地形収穫品33品の定義を確認してください。');
        }

        DB::transaction(function () use ($changes, $from, $to): void {
            // 管理者が別の枠にも割り当てた品を見落とさないよう、コードごとに全地形の配置を確認する。
            $slots = DB::table('items as i')
                ->join('item_categories as c', 'c.id', '=', 'i.category_id')
                ->join('terrain_harvest_items as h', 'h.item_id', '=', 'i.id')
                ->where('c.code', 'harvest')->whereIn('i.code', array_keys($changes))
                ->orderBy('i.id')->lockForUpdate()
                ->get(['i.id', 'i.code', 'i.name', 'i.description', 'h.terrain_code', 'h.specialty', 'h.rarity'])
                ->groupBy('code');

            foreach ($changes as $code => $change) {
                $rows = $slots->get($code);
                if (! $rows || $rows->count() !== 1) {
                    continue;
                }
                $item = $rows->first();
                if ($item->terrain_code !== $change['terrain_code'] || $item->rarity !== $change['rarity']
                    || (string) $item->specialty !== (string) $change['specialty']) {
                    continue;
                }

                // 品目ID・コード・重量・抽選枠・所持数は維持し、個別編集された欄は巻き戻し時も残す。
                $updates = [];
                foreach (['name', 'description'] as $field) {
                    if ($item->$field === $change[$from][$field]) {
                        $updates[$field] = $change[$to][$field];
                    }
                }
                if ($updates) {
                    DB::table('items')->where('id', $item->id)->update($updates);
                }
            }
        }, 3);
    }
};

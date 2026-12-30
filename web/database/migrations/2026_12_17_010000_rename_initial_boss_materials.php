<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // 後日のマスタ変更に影響されないよう、改名時点の新旧の初期値を固定する。
    private const BOSSES = [
        'tomori' => ['提灯ダコのトモリ', 'トモリ', 'ヨイカガリ', ['吸盤', '夜光墨', '発光腺', '提灯']],
        'shio' => ['珊瑚ヤドカリのシオ', 'シオ', 'ベニガラ', ['巻き貝', '大ばさみ', '紅珊瑚', '虹真珠']],
        'gonta' => ['山賊頭のゴンタ', 'ゴンタ', 'ザンガ', ['革袋', '赤鉢巻', '紅葉の留め具', '金印']],
        'yuki' => ['霜羽ライチョウのユキ', 'ユキ', 'シラハヤテ', ['綿毛', '風切羽', '紅羽', '氷冠']],
    ];

    public function up(): void
    {
        $this->renameMaterials(false);
    }

    public function down(): void
    {
        $this->renameMaterials(true);
    }

    private function renameMaterials(bool $reverse): void
    {
        $changes = [];
        foreach (self::BOSSES as $code => [$title, $short, $name, $parts]) {
            foreach ([...$parts, '息吹', '残響', '魂火', '御魂'] as $i => $part) {
                $suffix = $i < 4 ? 'との戦いで得られる素材。' : 'の討伐で手に入る霊的素材。';
                $changes["boss_{$code}_{$i}"] = [
                    'name' => [$short.'の'.$part, $name.'の'.$part],
                    'description' => [$title.$suffix, $name.$suffix],
                ];
            }
        }

        // 個別に編集した名前や説明はそれぞれ残す。開催済みの記録・配布済みの数量には触れない。
        DB::transaction(function () use ($changes, $reverse) {
            $items = DB::table('items')->whereIn('code', array_keys($changes))->lockForUpdate()
                ->get(['id', 'code', 'name', 'description']);
            foreach ($items as $item) {
                $updates = [];
                foreach ($changes[$item->code] as $field => [$old, $new]) {
                    if ($item->$field === ($reverse ? $new : $old)) {
                        $updates[$field] = $reverse ? $old : $new;
                    }
                }
                if ($updates) {
                    DB::table('items')->where('id', $item->id)->update($updates);
                }
            }
        });
    }
};

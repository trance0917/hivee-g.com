<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // 後日のカタログ変更から独立させ、旧名・新名・旧通常素材4品・新エピック名を固定する。
    private const BOSSES = [
        'tomori' => ['ヨイカガリ', '衣蛸', ['吸盤', '夜光墨', '発光腺', '提灯'], '夜光衣'],
        'shio' => ['ベニガラ', '栄螺鬼', ['巻き貝', '大ばさみ', '紅珊瑚', '虹真珠'], '虹真珠'],
        'gonta' => ['ザンガ', '山童', ['革袋', '赤鉢巻', '紅葉の留め具', '金印'], '霊木核'],
        'yuki' => ['シラハヤテ', '烏天狗', ['綿毛', '風切羽', '紅羽', '氷冠'], '神風羽'],
    ];

    public function up(): void
    {
        $this->rename(false);
    }

    public function down(): void
    {
        $this->rename(true);
    }

    private function rename(bool $reverse): void
    {
        $bosses = $materials = [];
        foreach (self::BOSSES as $code => [$old, $new, $parts, $epic]) {
            $bosses[$code] = $reverse ? [$new, $old] : [$old, $new];
            [$from, $to] = $bosses[$code];
            foreach ([...$parts, '息吹', '残響', '魂火', '御魂'] as $i => $part) {
                $suffix = $i < 4 ? 'との戦いで得られる素材。' : 'の討伐で手に入る霊的素材。';
                $before = $old.'の'.$part;
                $after = $new.'の'.($i === 3 ? $epic : $part);
                $materials["boss_{$code}_{$i}"] = [
                    'name' => $reverse ? [$after, $before] : [$before, $after],
                    'description' => [$from.$suffix, $to.$suffix],
                ];
            }
        }

        DB::transaction(function () use ($bosses, $materials) {
            // 品名と説明を別々に照合し、個別編集や新規構築時に登録済みの新名称は上書きしない。
            $items = DB::table('items')->whereIn('code', array_keys($materials))->lockForUpdate()
                ->get(['id', 'code', 'name', 'description']);
            foreach ($items as $item) {
                $updates = [];
                foreach ($materials[$item->code] ?? [] as $field => [$from, $to]) {
                    if ($item->$field === $from) {
                        $updates[$field] = $to;
                    }
                }
                if ($updates) {
                    DB::table('items')->where('id', $item->id)->update($updates);
                }
            }

            // 開催と配布結果は名称を複写している。テンプレート名は任意入力、倉庫・レシピはID参照のため変更しない。
            $this->renameSnapshots('boss_events', 'rules', $bosses, $materials);
            $this->renameSnapshots('boss_payouts', 'rewards', $bosses, $materials);
        }, 3);
    }

    private function renameSnapshots(string $table, string $column, array $bosses, array $materials): void
    {
        DB::table($table)->select('id', $column)->whereNotNull($column)->lockForUpdate()
            ->chunkById(100, function ($rows) use ($table, $column, $bosses, $materials) {
                foreach ($rows as $row) {
                    $data = json_decode($row->$column, false, flags: JSON_THROW_ON_ERROR);
                    $changed = false;
                    if ($column === 'rules') {
                        $names = $bosses[$data->code ?? ''] ?? null;
                        if ($names && ($data->name ?? null) === $names[0]) {
                            $data->name = $names[1];
                            $changed = true;
                        }
                    }

                    // 別のボスの素材や同じ品目の複数当選もあるので、開催コードや配列の位置で判定しない。
                    $loot = $column === 'rules' ? ($data->loot ?? []) : $data;
                    foreach ($loot as $item) {
                        $names = $materials[$item->code ?? '']['name'] ?? null;
                        if ($names && ($item->name ?? null) === $names[0]) {
                            $item->name = $names[1];
                            $changed = true;
                        }
                    }
                    if ($changed) {
                        DB::table($table)->where('id', $row->id)->update([
                            $column => json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                        ]);
                    }
                }
            });
    }
};

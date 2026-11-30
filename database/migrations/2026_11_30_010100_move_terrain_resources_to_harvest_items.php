<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const GROUPS = ['hunter' => 1, 'gatherer' => 2];
    private const RARITIES = ['normal', 'rare', 'super_rare'];

    public function up(): void
    {
        if (! Schema::hasColumn('terrains', 'default_resources')) {
            return; // データ確定・列削除の直後にプロセスが停止した場合の再実行。
        }

        $catalog = json_decode(file_get_contents(database_path('data/2026_11_30_terrain_harvest.json')), true, flags: JSON_THROW_ON_ERROR);
        DB::transaction(function () use ($catalog): void {
            foreach (['harvest' => '収穫物', 'equipment' => '装備品', 'consumable' => '消費品', 'premium' => '課金品'] as $code => $name) {
                DB::table('item_categories')->updateOrInsert(['code' => $code], ['name' => $name]);
            }
            $category = DB::table('item_categories')->where('code', 'harvest')->value('id');

            // 新規環境も同じ38地形で開始する。既存地形の名称・通行設定・色は管理値を優先する。
            foreach ($catalog as $code => $entry) {
                if (! DB::table('terrains')->where('code', $code)->exists()) {
                    DB::table('terrains')->insert(['code' => $code] + $entry['terrain']);
                }
            }

            $items = [];
            $harvestSlots = [];
            foreach (DB::table('terrains')->lockForUpdate()->get(['code', 'default_resources']) as $terrain) {
                $entry = $catalog[$terrain->code] ?? null;
                $old = json_decode($terrain->default_resources ?? 'null', true, flags: JSON_THROW_ON_ERROR);
                // CSVと同じ旧抽選表または空欄なら初期値を使い、編集済みの6枠は引き継ぐ。
                $usesCatalog = $old === null || $old === [] || ($entry !== null && $old == $entry['legacy']);
                $slots = $usesCatalog ? ($entry['harvest'] ?? []) : $old;
                if ($slots === []) {
                    continue; // マスタ外で収穫品も未設定の地形。
                }
                foreach ($this->readSlots($terrain->code, $slots) as [$specialty, $rarity, $code, $name]) {
                    if (isset($items[$code]) && $items[$code]['name'] !== $name) {
                        throw new RuntimeException("地形 {$terrain->code} の品目 {$code} に複数の表示名が設定されています。");
                    }
                    $items[$code] = ['code' => $code, 'category_id' => $category, 'name' => $name];
                    $harvestSlots[] = ['terrain_code' => $terrain->code, 'specialty' => $specialty, 'rarity' => $rarity, 'code' => $code];
                }
            }

            // 品目ごとの重量は再実行時にも保持する。品目IDを一括取得してから収穫枠へ紐づける。
            foreach (array_chunk($items, 150) as $batch) {
                DB::table('items')->upsert($batch, ['code'], ['category_id', 'name']);
            }
            $itemIds = DB::table('items')->pluck('id', 'code');
            foreach (array_chunk($harvestSlots, 150) as $batch) {
                $rows = [];
                foreach ($batch as $slot) {
                    $slot['item_id'] = $itemIds[$slot['code']];
                    unset($slot['code']);
                    $rows[] = $slot;
                }
                DB::table('terrain_harvest_items')->upsert($rows, ['terrain_code', 'specialty', 'rarity'], ['item_id']);
            }
        });

        // MySQLのDDLは暗黙コミットするため、全地形の検証・登録成功後にだけ旧列を削除する。
        Schema::table('terrains', fn (Blueprint $table) => $table->dropColumn('default_resources'));
    }

    /** 旧列を削除する前に、管理者の独自設定も漏れなく変換できることを確認する。 */
    private function readSlots(string $terrain, mixed $slots): iterable
    {
        if (! is_array($slots) || count($slots) !== count(self::GROUPS)) {
            throw new RuntimeException("地形 {$terrain} の収穫設定を6枠に対応付けられません。");
        }
        foreach (self::GROUPS as $group => $specialty) {
            if (! is_array($slots[$group] ?? null) || count($slots[$group]) !== count(self::RARITIES)) {
                throw new RuntimeException("地形 {$terrain} の {$group} の3枠を確認してください。");
            }
            foreach (self::RARITIES as $rarity) {
                $slot = $slots[$group][$rarity] ?? [];
                $code = $slot['item_id'] ?? null;
                $name = $slot['name'] ?? null;
                if (! is_string($code) || ! preg_match('/\A[a-z0-9_-]{1,64}\z/', $code)
                    || ! is_string($name) || trim($name) === '' || mb_strlen($name) > 100) {
                    throw new RuntimeException("地形 {$terrain} の {$group}/{$rarity} の品目コード・名前を確認してください。");
                }
                yield [$specialty, $rarity, $code, $name];
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('terrains', 'default_resources')) {
            Schema::table('terrains', fn (Blueprint $table) => $table->json('default_resources')->nullable()
                ->comment('地形の収穫品。系統・レアリティ別の品目コードと名前'));
        }

        // ロールバック時点の対応表を6枠JSONに復元する（旧rateは新仕様では保持しない）。
        DB::transaction(function (): void {
            $rows = DB::table('terrain_harvest_items as h')->join('items as i', 'i.id', '=', 'h.item_id')
                ->get(['h.terrain_code', 'h.specialty', 'h.rarity', 'i.code', 'i.name']);
            $groups = array_flip(self::GROUPS);
            foreach ($rows->groupBy('terrain_code') as $terrain => $items) {
                $json = [];
                foreach ($items as $item) {
                    $json[$groups[$item->specialty]][$item->rarity] = ['item_id' => $item->code, 'name' => $item->name];
                }
                DB::table('terrains')->where('code', $terrain)->update([
                    'default_resources' => json_encode($json, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ]);
            }
        });
    }
};

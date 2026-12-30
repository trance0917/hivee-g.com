<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            // IDは環境ごとに異なる。既存環境と、旧登録migrationを経た新規環境を同じ状態にする。
            $id = DB::table('items')->where('code', 'arca')->lockForUpdate()->value('id');
            if ($id === null) {
                return;
            }

            // 価格や抽選率を勝手に変更しない。該当品を含む販売設定だけを非公開にし、決済履歴は保持する。
            foreach ([
                ['shop_bundles', 'shop_bundle_items', 'bundle_id'],
                ['shop_gachas', 'shop_gacha_prizes', 'gacha_id'],
            ] as [$parent, $lines, $key]) {
                if (!Schema::hasTable($lines)) {
                    continue;
                }
                $offers = DB::table($lines)->where('item_id', $id);
                DB::table($parent)->whereIn('id', (clone $offers)->select($key))->update(['is_active' => false]);
                $offers->delete();
            }

            if (Schema::hasTable('login_bonus_rewards')) {
                $this->removeReward((int) $id);
            }

            // 帰着時に廃止品を再付与しない。受領済みの日付・GPSの待ち時間・遠征の進行状況は保持する。
            $this->removeRewardLines('harvest_expedition_members');
            $this->removeRewardLines('gps_harvest_states', 'user_id', 'result');
            $this->removeRewardLines('character_harvests', timestamp: 'created_at');
            $this->removeRewardLines('login_bonus_claims', timestamp: 'granted_at');

            // 妖精と現地収穫の在庫は別。廃止品を除いて空になる抽選枠だけを止める。
            foreach (['village_special_drop', 'village_gps_drop'] as $prefix) {
                $drops = DB::table($prefix.'_items')->where('item_id', $id);
                $slots = (clone $drops)->lockForUpdate()->get(['village_id', 'rarity']);
                $drops->delete();
                foreach ($slots as $slot) {
                    if (DB::table($prefix.'_items')->where('village_id', $slot->village_id)
                        ->where('rarity', $slot->rarity)->doesntExist()) {
                        DB::table($prefix.'_tables')->where('village_id', $slot->village_id)
                            ->update([$slot->rarity.'_rate_bps' => 0]);
                    }
                }
            }

            // 琥珀の剣本体・鉄鉱石3個の材料行と製作履歴、他の品の在庫には触れない。
            foreach ([
                'craft_recipe_ingredients', 'terrain_harvest_items', 'user_harvest_collection', 'inventory_uses',
                'inventory_discards', 'character_items', 'user_items',
            ] as $table) {
                DB::table($table)->where('item_id', $id)->delete();
            }
            DB::table('items')->where('id', $id)->delete();
        }, 3);
    }

    private function removeReward(int $id): void
    {
        // 複数候補の日は残った候補の数まで選択枠を縮める。候補のなくなった日は共通設定を使う。
        $rewards = DB::table('login_bonus_rewards')->where('item_id', $id);
        $days = (clone $rewards)->lockForUpdate()->pluck('streak_day');
        $rewards->delete();
        foreach ($days as $day) {
            $settings = DB::table('login_bonus_days')->where('streak_day', $day);
            $remaining = DB::table('login_bonus_rewards')->where('streak_day', $day)->count();
            if ($remaining === 0 && (int) $day === 0) {
                // 共通設定自体が廃止品だけなら、初期の共通報酬（銀鈴1個）へ戻す。
                $bell = DB::table('items')->where('code', 'twin_harvest_bell')->sole();
                DB::table('login_bonus_rewards')->insert(['streak_day' => 0, 'item_id' => $bell->id, 'quantity' => 1]);
                $remaining = 1;
            }
            if ($remaining === 0) {
                $settings->delete();
            } else {
                $settings->where('select_count', '>', $remaining)->update(['select_count' => $remaining]);
            }
        }
    }

    private function removeRewardLines(string $table, string $key = 'id', string $column = 'rewards', ?string $timestamp = null): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }

        // 受取記録そのものを消すと二重受取になるため、明細から対象品だけを除く。
        DB::table($table)->where($column, 'like', '%"arca"%')->select($key, $column)->lockForUpdate()
            ->chunkById(200, function ($rows) use ($table, $key, $column, $timestamp) {
                foreach ($rows as $row) {
                    $data = json_decode($row->$column, true, flags: JSON_THROW_ON_ERROR);
                    // GPSは報酬以外の再表示用データを同じJSONに格納している。
                    $lines = $column === 'result' ? ($data['rewards'] ?? []) : $data;
                    $kept = array_values(array_filter($lines, fn ($item) => ($item['code'] ?? null) !== 'arca'));
                    if (count($kept) === count($lines)) {
                        continue;
                    }
                    if ($column === 'result') {
                        $data['rewards'] = $kept;
                    } else {
                        $data = $kept;
                    }
                    $changes = [$column => json_encode($data, JSON_THROW_ON_ERROR)];
                    // MySQLのON UPDATE CURRENT_TIMESTAMPで取得日時が移行時刻にならないようにする。
                    if ($timestamp !== null) {
                        $changes[$timestamp] = DB::raw($timestamp);
                    }
                    DB::table($table)->where($key, $row->$key)->update($changes);
                }
            }, $key);
    }

    public function down(): void
    {
        // ユーザーごとの残高や候補は復元できない。ロールバックで架空の通貨を配らない。
    }
};

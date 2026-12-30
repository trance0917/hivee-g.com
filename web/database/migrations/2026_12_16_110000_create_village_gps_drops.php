<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // GPS用は空の状態から開始する。妖精の配布済み数量や残数を移行・複製しない。
        $rates = <<<'SQL'
            PRIMARY KEY (village_id),
            FOREIGN KEY (village_id) REFERENCES villages(id) ON DELETE CASCADE,
            CHECK (normal_rate_bps BETWEEN 0 AND 10000 AND rare_rate_bps BETWEEN 0 AND 10000
                AND normal_rate_bps + rare_rate_bps <= 10000)
            SQL;
        $stock = <<<'SQL'
            FOREIGN KEY (village_id) REFERENCES village_gps_drop_tables(village_id) ON DELETE CASCADE,
            FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE RESTRICT,
            UNIQUE (village_id, rarity, item_id),
            CHECK (rarity IN ('normal', 'rare')),
            CHECK (initial_quantity > 0 AND remaining_quantity BETWEEN 0 AND initial_quantity),
            CHECK (weight > 0)
            SQL;

        $sqlite = DB::getDriverName() === 'sqlite';
        if ($sqlite) {
            DB::statement("CREATE TABLE village_gps_drop_tables (
                village_id INTEGER NOT NULL,
                normal_rate_bps INTEGER NOT NULL,
                rare_rate_bps INTEGER NOT NULL,
                $rates
            ) STRICT, WITHOUT ROWID");
            DB::statement("CREATE TABLE village_gps_drop_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id INTEGER NOT NULL,
                rarity TEXT NOT NULL,
                item_id INTEGER NOT NULL,
                initial_quantity INTEGER NOT NULL,
                remaining_quantity INTEGER NOT NULL,
                weight INTEGER NOT NULL DEFAULT 1,
                $stock
            ) STRICT");
        } else {
            DB::statement("CREATE TABLE village_gps_drop_tables (
                village_id BIGINT UNSIGNED NOT NULL COMMENT 'GPSで現地採集する村ID',
                normal_rate_bps SMALLINT UNSIGNED NOT NULL COMMENT '現地採集1回あたりの特別ノーマル当選率。100で1%',
                rare_rate_bps SMALLINT UNSIGNED NOT NULL COMMENT '現地採集1回あたりの特別レア当選率。100で1%',
                $rates
            ) ENGINE=InnoDB COMMENT='村ごとのGPS専用追加抽選。残りの確率ははずれ'");
            DB::statement("CREATE TABLE village_gps_drop_items (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY COMMENT '現地採集の配置ID',
                village_id BIGINT UNSIGNED NOT NULL COMMENT 'GPS用の特別抽選を設定した村ID',
                rarity ENUM('normal','rare') NOT NULL COMMENT '現地採集の特別抽選枠',
                item_id BIGINT UNSIGNED NOT NULL COMMENT '当選時に渡す品目ID',
                initial_quantity INT UNSIGNED NOT NULL COMMENT 'GPS用に配置した総個数',
                remaining_quantity INT UNSIGNED NOT NULL COMMENT '全プレイヤーの現地採集で共有する残数。妖精用とは別在庫',
                weight INT UNSIGNED NOT NULL DEFAULT 1 COMMENT '在庫のある同じ抽選枠内の相対的な重み',
                $stock
            ) ENGINE=InnoDB COMMENT='村ごとのGPS専用の限定品と在庫'");
        }

        // GPS限定品も村独自アイテムの図鑑に載せる。品切れや配置終了後も登録済みの印を維持する。
        foreach (['insert', 'update'] as $event) {
            $write = 'UPDATE items SET is_village_collectible = 1 WHERE id = NEW.item_id AND is_village_collectible = 0';
            $body = $sqlite ? "BEGIN $write; END" : "FOR EACH ROW $write";
            DB::unprepared("CREATE TRIGGER village_gps_collectible_$event AFTER $event ON village_gps_drop_items $body");
        }
    }

    public function down(): void
    {
        foreach (['insert', 'update'] as $event) {
            DB::unprepared("DROP TRIGGER IF EXISTS village_gps_collectible_$event");
        }
        Schema::dropIfExists('village_gps_drop_items');
        Schema::dropIfExists('village_gps_drop_tables');
    }
};

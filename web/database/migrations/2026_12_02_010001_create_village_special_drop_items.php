<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $constraints = <<<'SQL'
            FOREIGN KEY (village_id) REFERENCES village_special_drop_tables(village_id) ON DELETE CASCADE,
            FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE RESTRICT,
            UNIQUE (village_id, rarity, item_id),
            CHECK (rarity IN ('normal', 'rare')),
            CHECK (initial_quantity > 0 AND remaining_quantity BETWEEN 0 AND initial_quantity),
            CHECK (weight > 0)
            SQL;

        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE TABLE village_special_drop_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id INTEGER NOT NULL,
                rarity TEXT NOT NULL,
                item_id INTEGER NOT NULL,
                initial_quantity INTEGER NOT NULL,
                remaining_quantity INTEGER NOT NULL,
                weight INTEGER NOT NULL DEFAULT 1,
                $constraints
            ) STRICT");

            return;
        }

        DB::statement("CREATE TABLE village_special_drop_items (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY COMMENT '限定品の配置ID',
            village_id BIGINT UNSIGNED NOT NULL COMMENT '特別抽選を設定した村ID',
            rarity ENUM('normal','rare') NOT NULL COMMENT '村内の特別抽選枠',
            item_id BIGINT UNSIGNED NOT NULL COMMENT '当選時に渡す品目ID。全カテゴリが対象',
            initial_quantity INT UNSIGNED NOT NULL COMMENT '村に配置した総個数',
            remaining_quantity INT UNSIGNED NOT NULL COMMENT '全プレイヤー共有の残り個数。0は品切れ',
            weight INT UNSIGNED NOT NULL DEFAULT 1 COMMENT '在庫のある同一枠の候補間で使う相対的な重み',
            $constraints
        ) ENGINE=InnoDB COMMENT='村の特別ドロップ候補と数量限定在庫'");
    }

    public function down(): void
    {
        Schema::dropIfExists('village_special_drop_items');
    }
};

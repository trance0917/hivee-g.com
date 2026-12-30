<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // CREATE時に制約も作る。SQLiteはテーブル作成後のADD CHECKに対応しない。
        $constraints = <<<'SQL'
            PRIMARY KEY (village_id),
            FOREIGN KEY (village_id) REFERENCES villages(id) ON DELETE CASCADE,
            CHECK (normal_rate_bps BETWEEN 0 AND 10000 AND rare_rate_bps BETWEEN 0 AND 10000
                AND normal_rate_bps + rare_rate_bps <= 10000)
            SQL;

        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE TABLE village_special_drop_tables (
                village_id INTEGER NOT NULL,
                normal_rate_bps INTEGER NOT NULL,
                rare_rate_bps INTEGER NOT NULL,
                $constraints
            ) STRICT, WITHOUT ROWID");

            return;
        }

        DB::statement("CREATE TABLE village_special_drop_tables (
            village_id BIGINT UNSIGNED NOT NULL COMMENT '特別抽選を行う収穫先の村ID',
            normal_rate_bps SMALLINT UNSIGNED NOT NULL COMMENT '収穫1回あたりの特別ノーマル当選率。100で1%',
            rare_rate_bps SMALLINT UNSIGNED NOT NULL COMMENT '収穫1回あたりの特別レア当選率。100で1%',
            $constraints
        ) ENGINE=InnoDB COMMENT='村ごとの追加ドロップ抽選設定。合計当選率の残りははずれ'");
    }

    public function down(): void
    {
        Schema::dropIfExists('village_special_drop_tables');
    }
};

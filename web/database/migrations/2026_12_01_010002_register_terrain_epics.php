<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // 手動登録と同じSQLを使う。各文は行末のセミコロンで終わる。
        $sql = file_get_contents(database_path('data/2026_12_01_terrain_epics.sql'));
        DB::transaction(function () use ($sql): void {
            foreach (preg_split('/;\h*(?:\R|$)/', trim($sql), flags: PREG_SPLIT_NO_EMPTY) as $statement) {
                DB::statement($statement);
            }
        });
    }

    public function down(): void
    {
        // 在庫や管理者の割当を保持する。地形の列を戻すときに割当も取り除かれる。
    }
};

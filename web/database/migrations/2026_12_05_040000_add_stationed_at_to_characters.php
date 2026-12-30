<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('characters', function (Blueprint $table) {
            // 既存の駐屯は実際の到着時刻を復元できないため、次に到着するまでNULLにする。
            $table->dateTime('stationed_at')->nullable()->comment('現在の村での駐屯開始日時。移動中・選択待ち・旧データはNULL');
            $table->index(['village_id', 'stationed_at', 'id'], 'characters_stationed_order');
        });
    }

    public function down(): void
    {
        // InnoDBは複合索引で外部キーを維持できると元の単独索引を外すため、先に戻す。
        if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)
            && ! Schema::hasIndex('characters', ['village_id'])) {
            Schema::table('characters', function (Blueprint $table) {
                $table->index('village_id', 'characters_village_id_foreign');
            });
        }
        Schema::table('characters', function (Blueprint $table) {
            $table->dropIndex('characters_stationed_order');
            $table->dropColumn('stationed_at');
        });
    }
};

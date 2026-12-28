<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 旧記録には収穫先のIDがないためNULLのまま残し、最初の新方式の成功時に移行する。
        Schema::table('gps_harvest_states', function (Blueprint $table) {
            $table->json('cell_cooldowns')->nullable()->comment('現地収穫のマス別解禁時刻（H3→Unixミリ秒、成功時に期限切れを除去）');
        });
    }

    public function down(): void
    {
        // 旧処理も最新の成功から3時間は全マスを制限する。直近の成功と受付番号は保持する。
        Schema::table('gps_harvest_states', fn (Blueprint $table) => $table->dropColumn('cell_cooldowns'));
    }
};

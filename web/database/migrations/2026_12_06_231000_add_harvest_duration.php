<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('terrains', function (Blueprint $table) {
            $table->unsignedSmallInteger('harvest_seconds')->default(0)->comment('収穫地に滞在する秒数。0は収穫後すぐ帰路につく');
        });
        Schema::table('harvest_expeditions', function (Blueprint $table) {
            $table->unsignedSmallInteger('harvest_seconds')->default(0)->comment('遠征受付時の収穫地の滞在秒数');
            $table->string('state', 12)->comment('waiting, outbound, harvesting, returning, done, cancelled')->change();
        });
    }

    public function down(): void
    {
        // 滞在中の隊は収穫済み。旧バージョンでも元の帰着予定に一度だけ荷下ろしする。
        DB::table('harvest_expeditions')->where('state', 'harvesting')
            ->update(['state' => 'returning', 'next_at' => DB::raw('return_at')]);
        Schema::table('harvest_expeditions', function (Blueprint $table) {
            $table->dropColumn('harvest_seconds');
            $table->string('state', 12)->comment('waiting, outbound, returning, done, cancelled')->change();
        });
        Schema::table('terrains', fn (Blueprint $table) => $table->dropColumn('harvest_seconds'));
    }
};

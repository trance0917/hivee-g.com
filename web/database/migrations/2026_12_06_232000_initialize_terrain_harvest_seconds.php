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
            $table->unsignedSmallInteger('harvest_seconds')->nullable()->comment('収穫滞在秒数。NULLは地形フラグの初期値、0は即時帰路')->change();
        });
        foreach ([[true, true, 30], [true, false, 60], [false, false, 90]] as [$pass, $develop, $seconds]) {
            DB::table('terrains')->where('can_pass', $pass)->where('is_developable', $develop)
                ->where('harvest_seconds', 0)->update(['harvest_seconds' => $seconds]);
        }
    }

    public function down(): void
    {
        // 管理者が調整した秒数を保持して旧形式に戻す。
        DB::table('terrains')->whereNull('harvest_seconds')->update(['harvest_seconds' => 0]);
        Schema::table('terrains', function (Blueprint $table) {
            $table->unsignedSmallInteger('harvest_seconds')->default(0)->comment('収穫地に滞在する秒数。0は収穫後すぐ帰路につく')->change();
        });
    }
};

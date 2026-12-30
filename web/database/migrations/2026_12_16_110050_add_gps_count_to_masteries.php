<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 既存の収穫はすべて妖精の遠征。個人熟練度を共有し、公開時だけ現地限定の訪問を除く。
        Schema::table('user_hunting_masteries', fn (Blueprint $table) => $table->unsignedBigInteger('gps_harvest_count')
            ->default(0)->comment('収穫回数のうちGPSで収穫した回数。本人以外の探索地図では除外'));
    }

    public function down(): void
    {
        // 訪問の区別を失うと旧画面で実際の滞在マスが公開されるため、履歴がある場合は戻さない。
        if (\Illuminate\Support\Facades\DB::table('user_hunting_masteries')->where('gps_harvest_count', '>', 0)->exists()) {
            throw new RuntimeException('GPS収穫記録があるため、公開範囲を維持したまま移行を戻せません。');
        }
        Schema::table('user_hunting_masteries', fn (Blueprint $table) => $table->dropColumn('gps_harvest_count'));
    }
};

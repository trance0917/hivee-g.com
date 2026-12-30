<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 現在地や端末を変えても待機時間は共通。生の座標は保存せず、最新の成功結果だけを保持する。
        Schema::create('gps_harvest_states', function (Blueprint $table) {
            $table->comment('ユーザーごとの直近の現地収穫');
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->uuid('request_id')->comment('同じ収穫操作の再送を識別するID');
            $table->dateTime('harvested_at', 3)->comment('前回の現地収穫が成功した時刻');
            $table->json('result')->comment('通信途絶・再表示用の直近の収穫結果');
        });
    }

    public function down(): void
    {
        // 公開範囲を守るため直前の移行を戻せない場合、先に待機時間と受取結果だけを消さない。
        if (DB::table('user_hunting_masteries')->where('gps_harvest_count', '>', 0)->exists()) {
            throw new RuntimeException('GPS収穫記録があるため、待機時間と受取結果を保持して移行の取り消しを中止しました。');
        }
        Schema::dropIfExists('gps_harvest_states');
    }
};

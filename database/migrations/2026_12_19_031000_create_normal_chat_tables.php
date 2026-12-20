<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 現在地はユーザーごとに最新のマスだけを持ち、送信先の検索と期限切れの掃除に索引を使う。
        Schema::create('chat_locations', function (Blueprint $table) {
            $table->comment('通常チャットの受信に使う一時的な現在地');
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->uuid('location_id')->comment('古い画面からの解除を区別する識別子');
            $table->char('cell', 15)->comment('現在地のH3セル（解像度8）');
            $table->timestamp('expires_at')->index();
            $table->index(['cell', 'expires_at']);
        });
        // 発言ごとの閲覧者だけを固定する。送受信者の位置を後から再計算する必要はない。
        Schema::create('chat_normal_readers', function (Blueprint $table) {
            $table->comment('通常チャットを送信時点で読める人（送信者を含む）');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('message_id')->constrained('chat_messages')->cascadeOnDelete();
            $table->primary(['user_id', 'message_id']);
        });
        if (Schema::getConnection()->getDriverName() === 'mysql') {
            Schema::table('chat_messages', function (Blueprint $table) {
                $table->unsignedTinyInteger('type')->comment('1=通常（GPS半径5マス）、2=所属村、3=全体、4=DM。旧区分の5〜8は配信しない')->change();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_normal_readers');
        Schema::dropIfExists('chat_locations');
        if (Schema::getConnection()->getDriverName() === 'mysql') {
            Schema::table('chat_messages', function (Blueprint $table) {
                $table->unsignedTinyInteger('type')->comment('1=滞在村、2=所属村、3=全体、4=DM、5=都道府県、6=同盟、7=周囲3マス、8=周囲6マス')->change();
            });
        }
    }
};

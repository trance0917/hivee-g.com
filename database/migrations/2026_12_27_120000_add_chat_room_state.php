<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 表示設定は端末から独立させる。未設定と「全室表示」を別の状態として扱う。
        Schema::create('chat_display_preferences', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->json('hidden');
        });
        // 全員分の未読レコードを投稿ごとに増やさず、最後に確認した発言だけを部屋別に保持する。
        Schema::create('chat_room_reads', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('room', 40);
            $table->unsignedBigInteger('message_id');
            $table->primary(['user_id', 'room']);
        });
        Schema::table('chat_messages', function (Blueprint $table) {
            // 村のメンションはDMの宛先・既読・メール通知とは分離する。
            $table->foreignId('mention_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('mention_name')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('mention_user_id');
            $table->dropColumn('mention_name');
        });
        Schema::dropIfExists('chat_room_reads');
        Schema::dropIfExists('chat_display_preferences');
    }
};

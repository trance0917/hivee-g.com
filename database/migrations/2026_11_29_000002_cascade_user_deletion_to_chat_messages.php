<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
            $table->dropForeign(['recipient_user_id']);
        });

        Schema::table('chat_messages', function (Blueprint $table): void {
            // 退会ユーザーの発言と、そのユーザー宛てのDMをDBの削除処理で消す。
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('recipient_user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
            $table->dropForeign(['recipient_user_id']);
        });

        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('recipient_user_id')->references('id')->on('users')->nullOnDelete();
        });
    }
};

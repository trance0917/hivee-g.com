<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // 既存の端末設定を同意とみなさず、未回答と両方OFFを区別する。
            $table->json('audio_preferences')->nullable()->comment('アカウント共通のBGM・効果音設定。未選択はNULL');
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('audio_preferences'));
    }
};

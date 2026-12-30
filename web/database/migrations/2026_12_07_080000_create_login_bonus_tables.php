<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('login_bonus_rewards', function (Blueprint $table) {
            $table->comment('連続ログイン日数ごとの倉庫報酬。0は未設定日に使う既定報酬');
            $table->unsignedInteger('streak_day')->comment('連続日数。0は既定報酬');
            $table->foreignId('item_id')->comment('付与する品目')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('quantity')->comment('1回の付与個数');
            $table->primary(['streak_day', 'item_id']);
        });
        Schema::create('login_bonus_claims', function (Blueprint $table) {
            $table->comment('アカウントごとの連続ログイン報酬の受取記録');
            $table->id();
            $table->foreignId('user_id')->comment('受け取ったユーザー')->constrained()->cascadeOnDelete();
            $table->date('login_date')->comment('日本時間でのログイン日');
            $table->unsignedInteger('streak_day')->comment('受取時点の連続日数');
            $table->json('rewards')->comment('実際に付与した品目、表示名、数量の控え');
            $table->timestamp('granted_at')->comment('倉庫に付与した時刻');
            $table->unique(['user_id', 'login_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('login_bonus_claims');
        Schema::dropIfExists('login_bonus_rewards');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 個人通知とは別管理。公開時刻の到来だけで表示を切り替え、配信ジョブは不要。
        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->string('category', 24)->comment('トップのお知らせ種別');
            $table->string('title', 100);
            $table->text('body')->comment('プレーンテキスト');
            $table->dateTime('published_at')->nullable()->comment('公開日時（日本時間）。NULLは下書き');
            $table->timestamps();
            $table->index(['published_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcements');
    }
};

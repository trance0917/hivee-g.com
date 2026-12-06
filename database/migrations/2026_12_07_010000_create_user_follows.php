<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_follows', function (Blueprint $table) {
            $table->comment('ユーザー間の片方向フォロー。解除後も初回通知の履歴を保持する。');
            $table->id();
            $table->foreignId('follower_id')->comment('フォローしたユーザー')->constrained('users')->cascadeOnDelete();
            $table->foreignId('followed_id')->comment('フォローされたユーザー')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->softDeletes()->comment('解除日時。再フォロー時にNULLへ戻す。');
            $table->unique(['follower_id', 'followed_id']);
            $table->index(['followed_id', 'deleted_at', 'follower_id']);
            $table->index(['follower_id', 'deleted_at', 'followed_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_follows');
    }
};

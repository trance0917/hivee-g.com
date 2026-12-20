<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 一方向の表示設定。公開ID・名前の変更やフォロー解除に左右されない。
        Schema::create('user_mutes', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('muted_user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->primary(['user_id', 'muted_user_id']);
            $table->index(['muted_user_id', 'user_id']);
        });

        // 通常発言と討伐発言は別テーブル。元の行が消えても審査に必要な一件だけを残す。
        Schema::create('user_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reporter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reported_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 32);
            $table->text('details')->nullable();
            $table->string('source', 16)->comment('profile=ユーザー、chat=通常発言、boss=討伐発言');
            $table->unsignedBigInteger('message_id')->nullable();
            $table->json('evidence')->nullable()->comment('閲覧権限を検証した発言の控え');
            $table->string('status', 16)->default('pending');
            $table->text('admin_note')->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['reporter_id', 'source', 'message_id']);
            $table->index(['status', 'id']);
            $table->index(['reported_user_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_reports');
        Schema::dropIfExists('user_mutes');
    }
};

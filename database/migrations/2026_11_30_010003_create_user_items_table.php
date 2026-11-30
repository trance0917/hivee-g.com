<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_items', function (Blueprint $table): void {
            $table->comment('ユーザー倉庫の品目別所持数。装備中の品を除く。');
            $table->id();
            $table->foreignId('user_id')->comment('所有ユーザーID')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->comment('保管する品目ID')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('quantity')->comment('所持個数。残数0で行を削除');
            $table->unique(['user_id', 'item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_items');
    }
};

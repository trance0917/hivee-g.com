<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_inventory_expansions', function (Blueprint $table): void {
            $table->comment('ユーザー倉庫の増枠履歴。初期200個に増枠分を加算。');
            $table->id();
            $table->foreignId('user_id')->comment('増枠対象ユーザーID')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('added_quantity')->comment('追加する容量（個数）');
            $table->enum('source_type', ['purchase', 'item'])->comment('購入または拡張アイテム使用');
            $table->string('grant_key', 128)->unique()->comment('同じ付与イベントの二重計上を防ぐ識別子');
            $table->timestamp('granted_at')->comment('増枠の確定日時');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_inventory_expansions');
    }
};

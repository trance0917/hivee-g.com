<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('character_items', function (Blueprint $table): void {
            $table->comment('妖精のカバンの品目別所持数。重量は個数×単体重量で集計。');
            $table->id();
            $table->foreignId('character_id')->comment('所有妖精ID')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->comment('保管する品目ID')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('quantity')->comment('所持個数。残数0で行を削除');
            $table->unique(['character_id', 'item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('character_items');
    }
};

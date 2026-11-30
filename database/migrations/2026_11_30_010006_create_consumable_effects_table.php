<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consumable_effects', function (Blueprint $table): void {
            $table->comment('消費アイテムを使うと発動する効果。');
            $table->id();
            $table->foreignId('item_id')->comment('消費する品目ID')->constrained()->cascadeOnDelete();
            $table->string('effect_code', 64)->comment('消費効果コード');
            $table->integer('value')->comment('効果量。倉庫拡張では増枠個数');
            $table->unique(['item_id', 'effect_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consumable_effects');
    }
};

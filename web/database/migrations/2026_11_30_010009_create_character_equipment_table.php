<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('character_equipment', function (Blueprint $table): void {
            $table->comment('妖精が装着している現物。1部位につき1個。');
            $table->id();
            $table->foreignId('character_id')->comment('装着中の妖精ID')->constrained()->cascadeOnDelete();
            $table->string('slot_code', 32)->comment('使用中の装備部位');
            $table->foreignId('item_id')->comment('倉庫から移した装備品ID');
            $table->unique(['character_id', 'slot_code']);
            $table->foreign(['item_id', 'slot_code'])->references(['item_id', 'slot_code'])->on('equipment_definitions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('character_equipment');
    }
};

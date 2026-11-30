<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('equipment_definitions', function (Blueprint $table): void {
            $table->comment('装備できる品目の部位と所属セット。');
            $table->foreignId('item_id')->primary()->comment('装備品の品目ID')->constrained()->restrictOnDelete();
            $table->string('slot_code', 32)->comment('装着可能な部位');
            $table->foreignId('set_id')->nullable()->comment('セットID。単品装備はNULL')->constrained('equipment_sets')->restrictOnDelete();
            $table->unique(['item_id', 'slot_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('equipment_definitions');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('equipment_effects', function (Blueprint $table): void {
            $table->comment('装備単体に付く能力効果。');
            $table->id();
            $table->foreignId('item_id')->comment('対象装備品ID')->references('item_id')->on('equipment_definitions')->cascadeOnDelete();
            $table->string('stat_code', 48)->comment('対象能力。例：移動速度・運搬重量上限');
            $table->enum('operation', ['add', 'percent', 'percentage_points'])->comment('固定値加算・相対％・確率ポイント加算');
            $table->decimal('value', 12, 4)->comment('効果量。percentの5は5％、percentage_pointsの2は2ポイント');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('equipment_effects');
    }
};

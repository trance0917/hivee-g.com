<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('equipment_set_effects', function (Blueprint $table): void {
            $table->comment('セット装備の必要部位数と発動効果。');
            $table->id();
            $table->foreignId('set_id')->comment('対象セットID')->constrained('equipment_sets')->cascadeOnDelete();
            $table->unsignedTinyInteger('required_pieces')->comment('効果が発動する装着部位数');
            $table->string('stat_code', 48)->comment('対象能力。例：移動速度・運搬重量上限');
            $table->enum('operation', ['add', 'percent', 'percentage_points'])->comment('固定値加算・相対％・確率ポイント加算');
            $table->decimal('value', 12, 4)->comment('効果量。percentの5は5％、percentage_pointsの2は2ポイント');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('equipment_set_effects');
    }
};

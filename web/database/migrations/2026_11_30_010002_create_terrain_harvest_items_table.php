<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('terrain_harvest_items', function (Blueprint $table): void {
            $table->comment('地形別の収穫品。1系統・1レアリティにつき1品。');
            $table->id();
            $terrainCode = $table->string('terrain_code', 32)->comment('収穫する地形のコード');
            // 既存の地形マスタと文字列外部キーの照合順序をそろえる。
            $collation = collect(Schema::getColumns('terrains'))->firstWhere('name', 'code')['collation'] ?? null;
            if ($collation) {
                $terrainCode->collation($collation);
            }
            $table->foreign('terrain_code')->references('code')->on('terrains')->cascadeOnDelete();
            $table->unsignedTinyInteger('specialty')->comment('収穫系統。1＝狩猟、2＝採集');
            $table->enum('rarity', ['normal', 'rare', 'super_rare'])->comment('全地形共通の抽選で選ばれるレアリティ');
            $table->foreignId('item_id')->comment('収穫する品目ID')->constrained()->restrictOnDelete();
            $table->unique(['terrain_code', 'specialty', 'rarity'], 'terrain_harvest_slot_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('terrain_harvest_items');
    }
};

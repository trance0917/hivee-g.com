<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 位置は箱の行に一つだけ保持。停止中も位置を保持し、同じ候補での再開時に引き直さない。
        Schema::create('treasure_chests', function (Blueprint $t) {
            $t->id();
            $t->string('name', 60)->unique();
            $t->foreignId('item_id')->constrained();
            $t->unsignedInteger('quantity');
            $t->foreignId('village_id')->constrained();
            $t->boolean('enabled')->default(true);
            $t->unsignedBigInteger('generation')->default(1);
            $t->timestamps();
            $t->index(['village_id', 'enabled', 'id']);
        });
        Schema::create('treasure_cells', function (Blueprint $t) {
            $t->foreignId('chest_id')->constrained('treasure_chests')->cascadeOnDelete();
            $t->foreignId('village_id')->constrained();
            $t->primary(['chest_id', 'village_id']);
        });
        Schema::create('treasure_finds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('chest_id')->constrained('treasure_chests');
            $t->unsignedBigInteger('generation');
            $t->foreignId('user_id')->constrained();
            $t->foreignId('village_id')->constrained();
            $t->foreignId('item_id')->constrained();
            $t->unsignedInteger('quantity');
            $t->string('source', 12);
            $t->timestamp('created_at');
            $t->unique(['chest_id', 'generation']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasure_finds');
        Schema::dropIfExists('treasure_cells');
        Schema::dropIfExists('treasure_chests');
    }
};

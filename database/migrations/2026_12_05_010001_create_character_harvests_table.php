<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 妖精ごとの収穫番号を共有し、二重クリック・別タブ・通信再送も1回の受取にする。
        Schema::create('character_harvests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('character_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('sequence');
            $table->foreignId('village_id')->constrained()->restrictOnDelete();
            $table->string('bell_code', 64)->nullable();
            $table->json('rewards')->comment('確定した品目・個数。再送しても抽選し直さない');
            $table->timestamp('created_at');
            $table->unique(['character_id', 'sequence']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('character_harvests');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('equipment_sets', function (Blueprint $table): void {
            $table->comment('セット装備の名称。');
            $table->id();
            $table->string('code', 64)->unique()->comment('セットの固定コード');
            $table->string('name', 100)->comment('セットの表示名');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('equipment_sets');
    }
};

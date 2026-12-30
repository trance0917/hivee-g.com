<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('terrains', fn (Blueprint $table) => $table->foreignId('epic_item_id')->nullable()
            ->comment('狩猟・採集共通の地形別エピック品目ID。NULLは未設定')
            ->constrained('items')->restrictOnDelete());
    }

    public function down(): void
    {
        Schema::table('terrains', fn (Blueprint $table) => $table->dropConstrainedForeignId('epic_item_id'));
    }
};

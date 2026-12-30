<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('villages', fn (Blueprint $table) => $table->string('flag_filename')->nullable()->comment('村旗のサムネイル画像'));
    }

    public function down(): void
    {
        Schema::table('villages', fn (Blueprint $table) => $table->dropColumn('flag_filename'));
    }
};

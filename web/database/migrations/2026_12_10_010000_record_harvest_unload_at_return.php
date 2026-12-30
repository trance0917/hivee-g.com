<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('harvest_expedition_members', function (Blueprint $table) {
            $table->boolean('unloaded_at_return')->nullable()->comment('帰着時に倉庫へ荷下ろししたか。帰着前と記録開始前はNULL');
        });
    }

    public function down(): void
    {
        Schema::table('harvest_expedition_members', function (Blueprint $table) {
            $table->dropColumn('unloaded_at_return');
        });
    }
};

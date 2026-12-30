<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('characters', function (Blueprint $table): void {
            $table->unsignedInteger('level')->default(1)->after('avatar')->comment('妖精の現在レベル');
            $table->unsignedBigInteger('exp')->default(0)->after('level')->comment('妖精の累計経験値');
        });
    }

    public function down(): void
    {
        Schema::table('characters', function (Blueprint $table): void {
            $table->dropColumn(['level', 'exp']);
        });
    }
};

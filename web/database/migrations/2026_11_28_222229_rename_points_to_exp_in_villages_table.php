<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('villages', function (Blueprint $table) {
            // 村のポイントを経験値（exp）へ名称変更する。
            $table->renameColumn('points', 'exp');
        });
    }

    public function down(): void
    {
        Schema::table('villages', function (Blueprint $table) {
            // ロールバック時は元のカラム名に戻す。
            $table->renameColumn('exp', 'points');
        });
    }
};

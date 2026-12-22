<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('characters', function (Blueprint $table) {
            // 遠征の帰路は変えず、同じ場所に再開村されても旧村への帰着とは区別する。
            $table->boolean('station_lost')->default(false)->comment('遠征中などに駐屯地が廃村。帰着時に所属村へ戻す');
        });
        // 廃村に伴う村別順位の解除で、全ボスの派遣記録を走査しない。
        Schema::table('boss_sorties', fn (Blueprint $table) => $table->index('home_id'));
    }

    public function down(): void
    {
        Schema::table('boss_sorties', fn (Blueprint $table) => $table->dropIndex(['home_id']));
        Schema::table('characters', fn (Blueprint $table) => $table->dropColumn('station_lost'));
    }
};

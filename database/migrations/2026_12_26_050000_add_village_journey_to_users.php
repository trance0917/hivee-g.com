<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 妖精が0体でも本人の移動は成立する。到着済みかは保存した時刻から判定する。
        Schema::table('users', fn (Blueprint $table) => $table->json('village_journey')->nullable()
            ->comment('直近の移籍の経路と出発・到着時刻。所属変更は出発時'));
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('village_journey'));
    }
};

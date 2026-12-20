<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // 未記入と消去後はどちらもNULL。既存会員に初期値の入力を求めない。
            $table->string('bio', 150)->nullable()->comment('村民手帳で公開する自己紹介');
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('bio'));
    }
};

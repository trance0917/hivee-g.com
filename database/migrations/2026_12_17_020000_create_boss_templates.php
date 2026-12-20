<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // テンプレートは予約と独立。保存だけでは定時戦闘や予告の対象にならない。
        Schema::create('boss_templates', function (Blueprint $table) {
            $table->id();
            $table->string('boss_code', 32);
            $table->string('name', 60);
            $table->json('settings')->comment('編集可能な予約条件・強さ・提供割合のみ。日時と場所は省略可');
            $table->timestamps();
            $table->unique(['boss_code', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('boss_templates');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 募集文は開村済みの中心だけに置き、精霊樹など他の更新と日時を分ける。
        Schema::table('villages', function (Blueprint $table) {
            $table->string('recruitment_message', 100)->nullable()->comment('村長からの募集メッセージ');
            $table->timestamp('recruitment_updated_at')->nullable()->comment('募集メッセージの最終更新日時');
        });
    }

    public function down(): void
    {
        Schema::table('villages', fn (Blueprint $table) => $table->dropColumn(['recruitment_message', 'recruitment_updated_at']));
    }
};

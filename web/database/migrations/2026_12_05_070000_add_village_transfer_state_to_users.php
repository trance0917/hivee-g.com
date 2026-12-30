<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('village_transfer_available_at')->nullable()->comment('次回の村移籍が可能な日時。初回入村・制限解除後はNULL');
            $table->uuid('village_transfer_token')->nullable()->comment('直近の村移籍操作番号。再送と古い確認画面を判別');
            $table->timestamp('village_joined_at')->nullable()->comment('現在の所属村への入村日時。初回入村と移籍時に更新')->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['village_transfer_available_at', 'village_transfer_token']);
            $table->timestamp('village_joined_at')->nullable()->comment('ユーザーの初回入村日時')->change();
        });
    }
};

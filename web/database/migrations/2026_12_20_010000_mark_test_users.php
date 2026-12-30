<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // メールなしのSNSユーザーもいるため、作成経路を明示して一覧で区別する。
            $table->boolean('is_test_user')->default(false)->comment('管理画面で作成したテストユーザー');
            $table->index(['is_test_user', 'deleted_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['is_test_user', 'deleted_at', 'id']);
            $table->dropColumn('is_test_user');
        });
    }
};

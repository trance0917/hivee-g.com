<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('users')->selectRaw('1')->whereNull('deleted_at')->whereRaw("TRIM(email) <> ''")
            ->groupByRaw('LOWER(TRIM(email))')->havingRaw('COUNT(*) > 1')->exists();
        if ($duplicates) {
            throw new RuntimeException('現役ユーザーのメールが重複しています。統合先を確認してから再実行してください。');
        }
        Schema::table('users', function (Blueprint $table) {
            $table->string('active_email')->nullable()->virtualAs("CASE WHEN deleted_at IS NULL THEN NULLIF(LOWER(TRIM(email)), '') END");
            $table->unique('active_email');
            $table->timestamp('email_login_enabled_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropUnique(['active_email']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['active_email', 'email_login_enabled_at']));
    }
};

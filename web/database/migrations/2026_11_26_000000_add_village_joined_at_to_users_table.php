<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            // 未所属のユーザーと、導入前に入村して正確な日時が分からないユーザーはNULL。
            $table->timestamp('village_joined_at')->nullable()->after('village_id')
                ->comment('ユーザーの初回入村日時');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('village_joined_at');
        });
    }
};

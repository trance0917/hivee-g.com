<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('harvest_expedition_members', function (Blueprint $table) {
            $table->timestamp('result_read_at')->nullable()->comment('所有者が帰着後の収穫明細を初めて開いた日時');
            $table->index(['user_id', 'cancelled', 'result_read_at', 'expedition_id'], 'harvest_member_unread_index');
        });
    }

    public function down(): void
    {
        Schema::table('harvest_expedition_members', function (Blueprint $table) {
            $table->dropIndex('harvest_member_unread_index');
            $table->dropColumn('result_read_at');
        });
    }
};

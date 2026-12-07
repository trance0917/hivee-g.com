<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('villages', function (Blueprint $table) {
            $table->timestamp('name_changed_at')->nullable()->comment('最後の命名・改名日時。村全体の30日待機の起点');
        });
        DB::table('villages')->whereNotNull('name')->update(['name_changed_at' => now()->subDays(30)]);
    }

    public function down(): void
    {
        Schema::table('villages', fn (Blueprint $table) => $table->dropColumn('name_changed_at'));
    }
};

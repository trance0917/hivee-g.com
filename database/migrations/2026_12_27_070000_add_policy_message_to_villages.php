<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 所属村の村人だけに伝える方針は、入村前にも表示する募集文と分ける。
        Schema::table('villages', function (Blueprint $table) {
            $table->string('policy_message', 200)->nullable()->comment('村長が村人に伝える村の方針');
            $table->timestamp('policy_updated_at')->nullable()->comment('村の方針の最終更新日時');
        });
    }

    public function down(): void
    {
        Schema::table('villages', fn (Blueprint $table) => $table->dropColumn(['policy_message', 'policy_updated_at']));
    }
};

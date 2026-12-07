<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('villages', function (Blueprint $table) {
            $table->boolean('has_had_residents')->default(false)->comment('過去に住民が所属した村。無人になっても保持');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('village_naming_pending')->default(false)->comment('現在の所属村で初入村時の命名を選択中');
        });

        // 現住民（退会済みも含む）と、所属村が明示された過去の記録を引き継ぐ。
        // 妖精の駐屯地・収穫先は所有者の所属を示さない。
        DB::table('villages')->whereIn('id', DB::table('users')->select('village_id'))
            ->orWhereIn('id', DB::table('harvest_expedition_members')->select('home_id'))
            ->orWhereIn('id', DB::table('village_hunting_masteries')->select('home_id'))
            ->orWhereIn('id', DB::table('village_mastery_contributions')->select('home_id'))
            ->orWhereIn('id', DB::table('chat_messages')->where('type', 2)->select('target_id'))
            ->update(['has_had_residents' => true]);
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('village_naming_pending'));
        Schema::table('villages', fn (Blueprint $table) => $table->dropColumn('has_had_residents'));
    }
};

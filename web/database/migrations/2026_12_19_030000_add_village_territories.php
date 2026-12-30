<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('terrains', function (Blueprint $table) {
            // 川・海・山は中心にできなくても周囲の土地には含められる。
            $table->boolean('is_territory_eligible')->default(true)->comment('村の周囲6マスへの編入可否');
        });
        DB::table('terrains')->whereIn('code', ['shrine', 'temple', 'amusement', 'theme_park'])
            ->orWhereIn('name', ['神社', '寺', '寺院', '遊園地', 'テーマパーク'])
            ->update(['is_territory_eligible' => false]);

        Schema::table('villages', function (Blueprint $table) {
            // 所属先を1行につき1つだけ持ち、同じ狩場を複数の村が確保できないようにする。
            $table->boolean('is_territory_eligible')->nullable()->comment('周囲への編入可否。NULLは地形を継承');
            $table->foreignId('center_village_id')->nullable()->comment('未所属はNULL、村の中心は自分自身のID')
                ->constrained('villages')->restrictOnDelete();
            $table->foreignId('mayor_user_id')->nullable()->comment('現在の村長。中心以外と無人の村はNULL')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('founded_at')->nullable()->comment('7マスで開村した日時。旧村は不明');
            $table->index(['center_village_id', 'terrain_code'], 'village_territory_terrain');
        });

        // マップの全セルを村に変換しない。利用歴のある旧村だけを保護し、テスト村の初期化は別操作にする。
        DB::transaction(function () {
            DB::table('villages')->where('has_had_residents', true)->orWhereNotNull('name')
                ->orWhereNotNull('flag_filename')->orWhere('level', '>', 1)->orWhere('exp', '>', 0)
                ->orWhereIn('id', DB::table('users')->whereNull('deleted_at')->select('village_id'))
                ->orWhereIn('id', DB::table('characters')->select('village_id'))
                ->orWhereIn('id', DB::table('characters')->whereNotNull('destination_village_id')->select('destination_village_id'))
                ->update(['center_village_id' => DB::raw('id')]);

            // 旧村の在籍者にも自動継承と同じ貢献度・在籍順を適用。無人なら次の入村者に委ねる。
            DB::table('villages')->whereNotNull('center_village_id')->update([
                'mayor_user_id' => DB::raw('(SELECT u.id FROM users AS u
                    LEFT JOIN village_mastery_contributions AS c ON c.home_id = u.village_id AND c.user_id = u.id
                    WHERE u.village_id = villages.id AND u.deleted_at IS NULL
                    ORDER BY COALESCE(c.contribution_bps, 0) DESC, u.village_joined_at IS NULL, u.village_joined_at, u.id LIMIT 1)'),
            ]);
        });
    }

    public function down(): void
    {
        // セル・地形・精霊樹の既存列と隣接表を維持したまま今回の関連を外す。
        Schema::table('villages', function (Blueprint $table) {
            $table->dropForeign(['center_village_id']);
            $table->dropForeign(['mayor_user_id']);
            $table->dropIndex('village_territory_terrain');
            $table->dropColumn(['center_village_id', 'mayor_user_id', 'founded_at', 'is_territory_eligible']);
        });
        Schema::table('terrains', fn (Blueprint $table) => $table->dropColumn('is_territory_eligible'));
    }
};

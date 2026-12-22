<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('villages', function (Blueprint $table) {
            // 期限を持つのは無人の中心だけ。定期処理は期限に達した行だけを読む。
            $table->dateTime('disbands_at')->nullable()->index()->comment('人口0から7日後の廃村予定日時。再入村で解除');
        });

        // 既存の無人村は最終退村日時が不明。更新日時では推測せず、導入時から丸7日間猶予を置く。
        DB::table('villages')->whereColumn('center_village_id', 'id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('users')
                ->whereColumn('users.village_id', 'villages.id')->whereNull('users.deleted_at'))
            ->update(['disbands_at' => now()->addDays(7)]);
    }

    public function down(): void
    {
        // 既に廃村になった村の復旧にはバックアップを使用する。
        Schema::table('villages', function (Blueprint $table) {
            $table->dropIndex(['disbands_at']);
            $table->dropColumn('disbands_at');
        });
    }
};

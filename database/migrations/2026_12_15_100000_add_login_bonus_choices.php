<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 候補の数量と選べる種類数を分離する。0 は個別設定のない日の共通設定。
        Schema::create('login_bonus_days', function (Blueprint $table) {
            $table->comment('通算ログインボーナスの日別選択数');
            $table->unsignedInteger('streak_day')->primary()->comment('既存の報酬表と共通の日数キー。0 は既定');
            $table->unsignedTinyInteger('select_count')->comment('選択して確定する種類数（1〜3）');
        });

        // 同じ日の再表示と未受取のままの日付変更を区別し、日数の巻き戻りを防ぐ。
        Schema::create('login_bonus_visits', function (Blueprint $table) {
            $table->comment('ログイン報酬の対象になった日。受取前も通算に含む');
            $table->foreignId('user_id')->comment('ログインしたユーザー')->constrained()->cascadeOnDelete();
            $table->date('login_date')->comment('日本時間のログイン日');
            $table->unsignedInteger('day')->comment('当日までの通算ログイン日数');
            $table->primary(['user_id', 'login_date']);
            $table->unique(['user_id', 'day']);
        });

        // 従来の品目・数量は残す。複数品を一括付与していた日は上限内で全品を選べる。
        DB::table('login_bonus_days')->insertUsing(
            ['streak_day', 'select_count'],
            DB::table('login_bonus_rewards')->groupBy('streak_day')
                ->selectRaw('streak_day, CASE WHEN COUNT(*) > 3 THEN 3 ELSE COUNT(*) END')
        );

        // 旧仕様の連続日数は途中でリセットされている。受取明細は書き換えず、利用者ごとに
        // 日付順で採番する。チャンク境界でも同じ利用者の日数を引き継ぐ。
        $owner = null;
        $day = 0;
        DB::table('login_bonus_claims')->select('user_id', 'login_date')
            ->orderBy('user_id')->orderBy('login_date')
            ->chunk(250, function ($claims) use (&$owner, &$day) {
                $rows = [];
                foreach ($claims as $claim) {
                    if ($owner !== $claim->user_id) {
                        $owner = $claim->user_id;
                        $day = 0;
                    }
                    $rows[] = ['user_id' => $owner, 'login_date' => $claim->login_date, 'day' => ++$day];
                }
                DB::table('login_bonus_visits')->insert($rows);
            });
    }

    public function down(): void
    {
        // 旧報酬表と倉庫への付与履歴は残す。
        Schema::dropIfExists('login_bonus_visits');
        Schema::dropIfExists('login_bonus_days');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 功績は所属期間では区切らない。移籍・再入村後も同じ村と本人で集計する。
        Schema::create('spirit_tree_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('village_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('reference')->nullable()->comment('奉納の再送識別子。成長の節目ではNULL');
            $table->string('kind', 24)->comment('offering 奉納、level_up レベル上昇');
            $table->unsignedTinyInteger('importance')->comment('1 個別の記録、2 成長の節目');
            $table->unsignedSmallInteger('before_level');
            $table->unsignedSmallInteger('after_level');
            $table->unsignedBigInteger('total_exp')->default(0)->comment('本人の功績に記録する奉納EXP');
            $table->unsignedBigInteger('tree_exp')->default(0)->comment('上限を適用して精霊樹に加算したEXP');
            $table->unsignedInteger('quantity')->default(0);
            $table->json('items')->nullable()->comment('奉納当時の品名・単価・数量などの明細');
            $table->timestamp('created_at');
            $table->unique(['user_id', 'reference']);
            $table->index(['village_id', 'id']);
            $table->index(['village_id', 'kind', 'id']);
            $table->index(['village_id', 'user_id', 'kind', 'id'], 'tree_member_history');
        });

        // 全村で抽選結果を共有し、期間中の地形マスタ変更で好みが入れ替わるのを防ぐ。
        Schema::create('spirit_tree_preferences', function (Blueprint $table) {
            $table->date('starts_on')->primary()->comment('5日間の開始日（日本時間）');
            $table->json('picks')->comment('重複しない通常枠3品と特別枠1品の品目ID');
        });

        // 節目の必要数は全村共通。品目の指定は持たず、収穫物・ボス素材とグレードで区別する。
        Schema::create('spirit_tree_requirements', function (Blueprint $table) {
            $table->unsignedSmallInteger('level')->primary()->comment('条件を満たして到達するレベル');
            $table->json('requirements');
            $table->timestamp('updated_at');
        });

        // 成長判定のたびに全村人の奉納履歴を読み直すことを避ける。
        Schema::create('spirit_tree_progress', function (Blueprint $table) {
            $table->foreignId('village_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('level');
            $table->json('quantities')->comment('種別・グレード単位の村全体の奉納数');
            $table->primary(['village_id', 'level']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('spirit_tree_progress');
        Schema::dropIfExists('spirit_tree_requirements');
        Schema::dropIfExists('spirit_tree_preferences');
        Schema::dropIfExists('spirit_tree_events');
    }
};

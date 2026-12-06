<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_items', fn (Blueprint $t) => $t->unsignedBigInteger('reserved_quantity')->default(0)->comment('出発待ちの遠征で確保した数量'));
        Schema::create('harvest_expeditions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('origin_id')->constrained('villages');
            $t->foreignId('target_id')->constrained('villages');
            $t->string('mode', 8);
            $t->string('title', 30)->nullable();
            $t->string('state', 12)->comment('waiting, outbound, returning, done, cancelled');
            $t->json('route')->comment('往路と復路のセル列・地形係数込みの秒数');
            $t->timestamp('next_at')->nullable();
            $t->timestamp('departed_at')->nullable();
            $t->timestamp('harvest_at')->nullable();
            $t->timestamp('return_at')->nullable();
            $t->index(['next_at', 'id']);
            $t->index(['origin_id', 'state']);
        });
        Schema::create('harvest_expedition_members', function (Blueprint $t) {
            $t->id();
            $t->foreignId('expedition_id')->constrained('harvest_expeditions')->cascadeOnDelete();
            $t->foreignId('character_id')->constrained('characters')->cascadeOnDelete();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->uuid('reference')->unique()->comment('申込の再送を識別する番号');
            $t->char('fingerprint', 64)->comment('同じ受付番号で別内容が再送されるのを防ぐ');
            $t->boolean('host');
            $t->boolean('cancelled')->default(false);
            $t->date('local_day')->nullable()->comment('駐屯地収穫を申し込んだ日本時間の日付');
            $t->unsignedInteger('level');
            $t->unsignedTinyInteger('specialty');
            $t->json('equipment')->comment('発動する装備効果の記録');
            $t->json('supplies')->comment('倉庫から取り置いた品と共有効果');
            $t->json('rewards')->nullable()->comment('当選枠・品目・個数。帰着後のみ本人に公開');
            $t->unsignedInteger('exp')->default(0);
            $t->index(['character_id', 'local_day']);
            $t->index(['user_id', 'id']);
        });
        Schema::table('characters', function (Blueprint $t) {
            $t->foreignId('harvest_expedition_id')->nullable()->constrained('harvest_expeditions')->nullOnDelete();
        });
        Schema::create('character_exp_awards', function (Blueprint $t) {
            $t->id();
            $t->foreignId('character_id')->constrained('characters')->cascadeOnDelete();
            $t->string('source', 32);
            $t->unsignedBigInteger('source_id');
            $t->unsignedInteger('amount');
            $t->timestamp('created_at');
            $t->unique(['character_id', 'source', 'source_id']);
        });
        $category = DB::table('item_categories')->where('code', 'consumable')->value('id');
        foreach (['leafdew_nectar' => ['若葉の花蜜', 150], 'moonlight_nectar' => ['月光の花蜜', 200], 'starcrown_nectar' => ['星冠の花蜜', 300]] as $code => [$name, $percent]) {
            DB::table('items')->updateOrInsert(['code' => $code], ['category_id' => $category, 'name' => $name,
                'unit_weight' => 10, 'description' => "遠征に参加した全妖精の獲得EXPが{$percent}%になる。"]);
            DB::table('consumable_effects')->updateOrInsert(['item_id' => DB::table('items')->where('code', $code)->value('id'),
                'effect_code' => 'expedition_exp_percent'], ['value' => $percent]);
        }
    }

    public function down(): void
    {
        DB::table('consumable_effects')->where('effect_code', 'expedition_exp_percent')->delete();
        Schema::table('characters', fn (Blueprint $t) => $t->dropConstrainedForeignId('harvest_expedition_id'));
        Schema::table('user_items', fn (Blueprint $t) => $t->dropColumn('reserved_quantity'));
        Schema::dropIfExists('character_exp_awards');
        Schema::dropIfExists('harvest_expedition_members');
        Schema::dropIfExists('harvest_expeditions');
    }
};

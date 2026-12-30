<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 段階ごとのコインと複数の品目を分ける。コインのみ・未設定でも段階は残る。
        Schema::table('blessing_rewards', function (Blueprint $table) {
            $table->unsignedInteger('coins')->default(0)->comment('祝福の種類・段階ごとに付与する無償コイン');
        });
        Schema::create('blessing_reward_items', function (Blueprint $table) {
            $table->unsignedSmallInteger('threshold');
            $table->foreign('threshold')->references('threshold')->on('blessing_rewards')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
            $table->unsignedSmallInteger('quantity');
            $table->unsignedSmallInteger('position')->default(0);
            $table->primary(['threshold', 'item_id']);
        });

        // 以前に設定した1品を先頭に引き継ぐ。個人の受領記録には触れない。
        DB::table('blessing_reward_items')->insertUsing(['threshold', 'item_id', 'quantity'],
            DB::table('blessing_rewards')->whereNotNull('item_id')->select('threshold', 'item_id', 'quantity'));
        Schema::table('blessing_rewards', function (Blueprint $table) {
            $table->dropForeign(['item_id']);
            $table->dropColumn(['item_id', 'quantity']);
        });
    }

    public function down(): void
    {
        // 旧仕様に収まらない報酬を黙って消さない。
        if (DB::table('blessing_rewards')->where('coins', '>', 0)->exists()
            || DB::table('blessing_reward_items')->groupBy('threshold')->havingRaw('count(*) > 1')->exists()) {
            throw new RuntimeException('無償コインと複数品目の設定を退避し、各段階を1品以下に戻してください。');
        }
        Schema::table('blessing_rewards', function (Blueprint $table) {
            $table->foreignId('item_id')->nullable()->constrained('items')->restrictOnDelete();
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->dropColumn('coins');
        });
        foreach (DB::table('blessing_reward_items')->get() as $line) {
            DB::table('blessing_rewards')->where('threshold', $line->threshold)
                ->update(['item_id' => $line->item_id, 'quantity' => $line->quantity]);
        }
        Schema::dropIfExists('blessing_reward_items');
    }
};

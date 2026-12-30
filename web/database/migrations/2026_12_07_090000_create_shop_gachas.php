<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_gachas', function (Blueprint $t) {
            $t->comment('ショップで公開する有料ガチャの枠と販売条件');
            $t->id();
            $t->string('name', 100)->comment('ショップ表示名');
            $t->unsignedInteger('price')->nullable()->comment('1回のコイン価格。未設定は下書き');
            $t->unsignedInteger('position')->default(0)->comment('ショップ表示順');
            $t->boolean('is_active')->default(false)->comment('公開するか');
            $t->date('starts_on')->nullable()->comment('販売開始日（日本時間）');
            $t->date('ends_on')->nullable()->comment('販売最終日（日本時間、NULLは期限なし）');
        });
        Schema::create('shop_gacha_prizes', function (Blueprint $t) {
            $t->comment('有料ガチャの景品と1枠あたりの絶対確率');
            $t->foreignId('gacha_id')->comment('ガチャ枠')->constrained('shop_gachas')->cascadeOnDelete();
            $t->foreignId('item_id')->comment('当選時に1個付与する品目')->constrained()->restrictOnDelete();
            $t->unsignedSmallInteger('chance_bp')->comment('当選確率。1は0.01%、合計10000で公開');
            $t->unsignedInteger('position')->comment('抽選内訳の表示順');
            $t->primary(['gacha_id', 'item_id']);
        });
        Schema::table('shop_orders', fn (Blueprint $t) => $t->json('gacha_details')->nullable()->comment('抽選当時の確率表、確認内容の署名、当選順の景品ID'));
        Schema::table('shop_coin_entries', fn (Blueprint $t) => $t->unsignedBigInteger('paid_balance_after')->default(0)->comment('購入特典を含む有料コインの取引後残高'));

        // 過去の取引も順に再計算する。購入以外の入金は有料扱いしない。
        DB::transaction(function () {
            $paid = [];
            $entries = DB::table('shop_coin_entries as e')->join('shop_orders as o', 'o.id', '=', 'e.order_id')
                ->select('e.id', 'e.user_id', 'e.delta', 'e.balance_after', 'o.kind', 'o.base_coins', 'o.bonus_coins')
                ->whereNotNull('e.user_id')->lazyById(500, 'e.id', 'id');
            foreach ($entries as $entry) {
                $credit = $entry->kind === 'topup' ? min(max(0, $entry->delta), $entry->base_coins + $entry->bonus_coins) : 0;
                $paid[$entry->user_id] = min($entry->balance_after, ($paid[$entry->user_id] ?? 0) + $credit);
                DB::table('shop_coin_entries')->where('id', $entry->id)->update(['paid_balance_after' => $paid[$entry->user_id],
                    'created_at' => DB::raw('created_at')]);
            }
            foreach (['装備ガチャ', '狩猟用装備ガチャ', '採集用装備ガチャ', '武器ガチャ', '防具ガチャ'] as $i => $name) {
                DB::table('shop_gachas')->insert(['name' => $name, 'position' => ($i + 1) * 10]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('shop_coin_entries', fn (Blueprint $t) => $t->dropColumn('paid_balance_after'));
        Schema::table('shop_orders', fn (Blueprint $t) => $t->dropColumn('gacha_details'));
        Schema::dropIfExists('shop_gacha_prizes');
        Schema::dropIfExists('shop_gachas');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_orders', function (Blueprint $table) {
            $table->comment('ショップの購入依頼と注文時点の明細。退会後も取引記録を保持する。');
            $table->id();
            $table->foreignId('user_id')->nullable()->comment('購入者。物理削除後はNULL')->constrained()->nullOnDelete();
            $table->uuid('reference')->comment('同じ購入の再送・復帰に使う取引番号');
            $table->string('kind', 16)->comment('topup: コイン購入、item: 商品購入');
            $table->string('status', 16)->comment('pending, completed, cancelled, failed');
            $table->string('provider', 24)->comment('mock: 模擬決済、wallet: コイン残高払い');
            $table->string('provider_reference')->nullable()->comment('外部決済の取引識別子');
            $table->string('product_code')->comment('購入時のプランまたは品目コード');
            $table->string('product_name')->comment('購入時の表示名');
            $table->unsignedInteger('quantity')->comment('購入数');
            $table->unsignedInteger('unit_coins')->default(0)->comment('商品1個のコイン価格');
            $table->unsignedInteger('amount_jpy')->default(0)->comment('決済額（円）');
            $table->unsignedInteger('base_coins')->default(0)->comment('基本付与コイン');
            $table->unsignedTinyInteger('bonus_percent')->default(0)->comment('購入時のボーナス率（％）');
            $table->unsignedInteger('bonus_coins')->default(0)->comment('ボーナス付与コイン');
            $table->timestamp('created_at')->comment('注文受付日時');
            $table->timestamp('completed_at')->nullable()->comment('取引確定日時');
            $table->unique(['user_id', 'reference']);
            $table->unique(['provider', 'provider_reference']);
            $table->index(['user_id', 'kind', 'id']);
        });
        Schema::create('shop_coin_entries', function (Blueprint $table) {
            $table->comment('ショップ専用コインの確定済み増減。1注文に1仕訳。');
            $table->id();
            $table->foreignId('order_id')->unique()->comment('対応する注文')->constrained('shop_orders')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->comment('残高の所有者')->constrained()->nullOnDelete();
            $table->bigInteger('delta')->comment('コイン増減。使用時は負');
            $table->unsignedBigInteger('balance_after')->comment('この取引が確定した直後の残高');
            $table->timestamp('created_at')->comment('記帳日時');
            $table->index(['user_id', 'id']);
        });
        DB::table('items')->where('code', 'twin_harvest_bell')->where('name', '双穂の稲鈴')->update(['name' => '喜びの稲鈴']);
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_coin_entries');
        Schema::dropIfExists('shop_orders');
        DB::table('items')->where('code', 'twin_harvest_bell')->where('name', '喜びの稲鈴')->update(['name' => '双穂の稲鈴']);
    }
};

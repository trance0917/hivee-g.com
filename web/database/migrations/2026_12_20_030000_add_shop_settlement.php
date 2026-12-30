<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // セッションIDは既存のprovider_referenceの一意制約で保護。実売上と試験取引を混ぜない。
        Schema::table('shop_orders', function (Blueprint $t) {
            // MySQLの旧設定で先頭のTIMESTAMPに付いた自動更新を外し、入金時に受付日時を変えない。
            if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $t->timestamp('created_at')->useCurrent()->comment('注文受付日時')->change();
            }
            $t->boolean('stripe_live')->default(false);
            $t->string('payment_intent')->nullable()->unique();
            $t->index(['provider', 'stripe_live', 'status', 'completed_at'], 'shop_sales_date');
            $t->index(['kind', 'id']);
            $t->index('reference');
        });
        // 旧残高の期限を推測して遡及失効させない。移行後の購入だけが期限別の行を持つ。
        Schema::create('shop_coin_lots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->unique()->constrained('shop_orders')->restrictOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedInteger('remaining')->comment('基本とボーナスを合算した未使用数');
            $t->dateTime('expires_at')->comment('付与の翌年同時刻。境界を含めて利用不可');
            $t->dateTime('closed_at')->nullable()->comment('全量使用または失効の処理時刻');
            $t->index(['user_id', 'closed_at', 'expires_at', 'id'], 'coin_lot_owner');
            $t->index(['closed_at', 'expires_at', 'user_id'], 'coin_lot_due');
        });
        Schema::create('shop_coin_allocations', function (Blueprint $t) {
            $t->foreignId('order_id')->constrained('shop_orders')->restrictOnDelete();
            $t->foreignId('lot_id')->constrained('shop_coin_lots')->restrictOnDelete();
            $t->unsignedInteger('quantity')->comment('使用・失効注文でこの購入分から差し引いた数');
            $t->primary(['order_id', 'lot_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_coin_allocations');
        Schema::dropIfExists('shop_coin_lots');
        Schema::table('shop_orders', function (Blueprint $t) {
            $t->dropIndex('shop_sales_date');
            $t->dropIndex(['kind', 'id']);
            $t->dropIndex(['reference']);
            $t->dropUnique(['payment_intent']);
            $t->dropColumn(['stripe_live', 'payment_intent']);
        });
    }
};

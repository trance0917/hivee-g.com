<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_bundles', function (Blueprint $t) {
            $t->comment('ショップのセット商品と販売条件。日付は日本時間');
            $t->id();
            $t->string('code', 100)->unique()->comment('変更しない販売コード。画像名と注文履歴に使用');
            $t->string('name')->comment('セット名');
            $t->unsignedInteger('price')->comment('1セットのショップコイン価格');
            $t->string('note')->nullable()->comment('商品備考。{savings} は単品合計との差額');
            $t->date('starts_on')->nullable()->comment('販売開始日。当日を含む。NULLは開始日の指定なし');
            $t->date('ends_on')->nullable()->comment('販売終了日。当日を含む。NULLは期限なし');
            $t->unsignedInteger('purchase_limit')->nullable()->comment('期間内のアカウント別購入上限。NULLは無制限');
            $t->boolean('is_active')->default(false)->comment('ショップで販売するか');
        });
        Schema::create('shop_bundle_items', function (Blueprint $t) {
            $t->comment('セット1個に含まれる品目・個数');
            $t->foreignId('bundle_id')->constrained('shop_bundles')->cascadeOnDelete();
            $t->foreignId('item_id')->constrained('items')->restrictOnDelete();
            $t->unsignedInteger('quantity')->comment('1セットに含める個数');
            $t->unsignedInteger('position')->comment('内訳の表示順');
            $t->primary(['bundle_id', 'item_id']);
        });
        Schema::table('shop_orders', function (Blueprint $t) {
            $t->json('bundle_details')->nullable()->comment('購入時のセット構成、数量、備考と確認内容の署名');
            $t->index(['user_id', 'kind', 'product_code', 'completed_at'], 'shop_orders_bundle_limit');
        });
    }

    public function down(): void
    {
        Schema::table('shop_orders', function (Blueprint $t) {
            $t->dropIndex('shop_orders_bundle_limit');
            $t->dropColumn('bundle_details');
        });
        Schema::dropIfExists('shop_bundle_items');
        Schema::dropIfExists('shop_bundles');
    }
};

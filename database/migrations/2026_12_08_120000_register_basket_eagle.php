<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('items')->updateOrInsert(['code' => 'basket_eagle'], [
            'name' => '籠持ちの大鷲',
            'description' => '駐屯中の妖精のもとへ飛び、バッグの収穫物をすべて倉庫に届ける。1回につき1羽を使用する。',
            'category_id' => DB::table('item_categories')->where('code', 'consumable')->sole()->id,
            'shop_price_coins' => 50,
        ]);
    }

    public function down(): void
    {
        DB::table('items')->where('code', 'basket_eagle')->update(['shop_price_coins' => null]);
    }
};

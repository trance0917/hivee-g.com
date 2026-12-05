<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('characters', function (Blueprint $table) {
            $table->unsignedTinyInteger('slot')->default(1)->comment('妖精の所有枠番号（1～10）')->change();
            $table->string('name', 50)->nullable()->comment('妖精の表示名。購入後の選択待ちはNULL')->change();
            $table->unsignedTinyInteger('specialty')->nullable()->comment('得意分野。1=狩猟、2=採集、NULL=購入後の選択待ち')->change();
        });
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->string('kind', 16)->comment('topup: コイン購入、item: 商品購入、fairy: 妖精の追加')->change();
        });
    }

    public function down(): void
    {
        if (DB::table('characters')->whereNull('name')->orWhereNull('specialty')->exists()) {
            throw new RuntimeException('購入済みの妖精の名前と系統を確定してからロールバックしてください。');
        }
        Schema::table('characters', function (Blueprint $table) {
            $table->unsignedTinyInteger('slot')->default(1)->comment('キャラクター枠番号（1～3）。枠解放・範囲検証はアプリ側で判定')->change();
            $table->string('name', 50)->comment('表示キャラクター名（変更可能）')->change();
            $table->unsignedTinyInteger('specialty')->comment('得意分野：1=狩猟、2=採集')->change();
        });
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->string('kind', 16)->comment('topup: コイン購入、item: 商品購入')->change();
        });
    }
};

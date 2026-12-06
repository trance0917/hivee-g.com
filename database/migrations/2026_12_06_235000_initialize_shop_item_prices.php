<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->setComment('ショップの販売単価（コイン）。NULLは価格未設定で販売停止');

        // 移行時点の販売単価。管理者がすでに変更した品目の価格は優先する。
        $prices = [
            30 => ['leafdew_nectar'],
            50 => ['moonlight_nectar', 'twin_harvest_bell'],
            80 => ['starcrown_nectar'],
            90 => ['golden_harvest_bells'],
            100 => ['twig_bow', 'amber_sword', 'bud_staff', 'leaf_sickle', 'warehouse_expansion_ticket', 'village_transfer_reset_ticket'],
            130 => ['midnight_harvest_bells'],
        ];
        DB::transaction(function () use ($prices) {
            foreach ($prices as $price => $codes) {
                DB::table('items')->whereIn('code', $codes)->whereNull('shop_price_coins')->update(['shop_price_coins' => $price]);
            }
        });
    }

    public function down(): void
    {
        // 旧版もこの列の値を設定価格より優先する。管理者による改定額を保持する。
        $this->setComment('管理画面で設定した販売単価。NULLはショップの既定価格');
    }

    private function setComment(string $comment): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('items', function (Blueprint $table) use ($comment) {
                $table->unsignedInteger('shop_price_coins')->nullable()->comment($comment)->change();
            });
        }
    }
};

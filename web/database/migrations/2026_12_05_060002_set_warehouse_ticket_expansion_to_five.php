<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->setAmount(5);
    }

    public function down(): void
    {
        $this->setAmount(10);
    }

    private function setAmount(int $amount): void
    {
        // 次に使う券の効果と説明だけを変更する。確定済みの増枠は使用時点の値を保持する。
        DB::transaction(function () use ($amount) {
            $ticket = DB::table('items')->where('code', 'warehouse_expansion_ticket')->sole();
            $effect = DB::table('consumable_effects')->where('item_id', $ticket->id)->where('effect_code', 'warehouse_capacity')->sole();
            DB::table('consumable_effects')->where('id', $effect->id)->update(['value' => $amount]);
            DB::table('items')->where('id', $ticket->id)->update([
                'description' => "使うと、倉庫に保管できる個数が永久に{$amount}個増える。",
            ]);
        });
    }
};

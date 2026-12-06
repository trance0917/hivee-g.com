<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::transaction(function () {
            $code = ['code' => 'village_transfer_reset_ticket'];
            DB::table('items')->updateOrInsert($code, [
                'category_id' => DB::table('item_categories')->where('code', 'consumable')->sole()->id,
                'name' => '村移籍時間リセットチケット', 'rarity' => 'normal', 'unit_weight' => 1,
                'description' => '村移籍の待機期間中に使うと、すぐに次の村へ移籍できます。',
            ]);
            DB::table('consumable_effects')->updateOrInsert([
                'item_id' => DB::table('items')->where($code)->sole()->id, 'effect_code' => 'village_transfer_reset',
            ], ['value' => 1, 'duration_seconds' => null]);
        });
    }

    public function down(): void
    {
        // 配布済みの在庫と使用履歴が参照しているため品目IDは保持し、使用効果だけを取り消す。
        DB::table('consumable_effects')->where('effect_code', 'village_transfer_reset')
            ->where('item_id', DB::table('items')->where('code', 'village_transfer_reset_ticket')->value('id'))->delete();
    }
};

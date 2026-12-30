<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', fn (Blueprint $t) => $t->boolean('is_village_collectible')->default(false)
            ->comment('村独自枠に登録された品目。配置終了後も図鑑の対象になる'));
        // 配置マスタは運営がSQLからも編集する。登録時にマークし、在庫切れや配置削除では外さない。
        foreach (['insert', 'update'] as $event) {
            $write = 'UPDATE items SET is_village_collectible = 1 WHERE id = NEW.item_id AND is_village_collectible = 0';
            $body = DB::getDriverName() === 'sqlite' ? "BEGIN $write; END" : "FOR EACH ROW $write";
            DB::unprepared("CREATE TRIGGER village_collectible_$event AFTER $event ON village_special_drop_items $body");
        }
        DB::table('items')->whereIn('id', DB::table('village_special_drop_items')->select('item_id'))
            ->update(['is_village_collectible' => true]);
    }

    public function down(): void
    {
        foreach (['insert', 'update'] as $event) {
            DB::unprepared("DROP TRIGGER IF EXISTS village_collectible_$event");
        }
        Schema::table('items', fn (Blueprint $t) => $t->dropColumn('is_village_collectible'));
    }
};

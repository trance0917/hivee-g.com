<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // 同じ行を更新し、品目の category_id を維持する。変更済みの環境では対象行がない。
        DB::table('item_categories')->where('code', 'premium')->update([
            'code' => 'other',
            'name' => 'その他',
        ]);
    }

    public function down(): void
    {
        DB::table('item_categories')->where('code', 'other')->update([
            'code' => 'premium',
            'name' => '課金品',
        ]);
    }
};

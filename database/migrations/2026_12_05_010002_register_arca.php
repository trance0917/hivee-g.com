<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // カテゴリIDは環境ごとに異なるため、画像ディレクトリと同じ固定コードで取得する。
        $category = DB::table('item_categories')->where('code', 'other')->sole();

        DB::table('items')->insert([
            'code' => 'arca',
            'name' => 'アルカ',
            'category_id' => $category->id,
            'unit_weight' => 0,
            'description' => '双葉の刻印が入った金貨。村で使われる通貨で、単位はアルカ（Arca）。',
        ]);
    }

    public function down(): void
    {
        // 所持品や村の配置で参照中のアルカは、既存の外部キー制約で削除を防ぐ。
        DB::table('items')->where('code', 'arca')->delete();
    }
};

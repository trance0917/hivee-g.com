<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('items', function (Blueprint $table): void {
            $table->comment('収穫・装備・消費・課金に共通する品目マスタ。');
            $table->id();
            $table->string('code', 64)->unique()->comment('地形データの文字列item_idに対応する固定コード');
            $table->string('name', 100)->comment('品目の表示名');
            $table->foreignId('category_id')->comment('表示分類ID')->constrained('item_categories')->restrictOnDelete();
            $table->unsignedInteger('unit_weight')->default(10)->comment('妖精のカバンでの1個の重量。標準10');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('items');
    }
};

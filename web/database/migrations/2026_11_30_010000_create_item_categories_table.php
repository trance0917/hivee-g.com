<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('item_categories', function (Blueprint $table): void {
            $table->comment('倉庫に表示するアイテムの分類。');
            $table->id();
            $table->string('code', 32)->unique()->comment('分類コード');
            $table->string('name', 50)->comment('分類の表示名');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_categories');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_harvest_collection', function (Blueprint $t) {
            $t->comment('図鑑の品目別入手実績。各ユーザー・品目に1行。所在地を保持しない');
            $t->foreignId('user_id')->comment('妖精の所有者')->constrained()->cascadeOnDelete();
            $t->foreignId('item_id')->comment('収穫した品目')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('harvested_quantity')->default(0)->comment('全妖精が収穫で持ち帰った累計個数。購入等のみなら0');
            $t->primary(['user_id', 'item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_harvest_collection');
    }
};

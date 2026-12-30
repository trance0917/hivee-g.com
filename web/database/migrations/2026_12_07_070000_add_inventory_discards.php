<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->boolean('is_discardable')->default(true)->comment('ユーザー倉庫から廃棄できる品目');
        });
        DB::table('items')->where('code', 'arca')->update(['is_discardable' => false]);

        Schema::create('inventory_discards', function (Blueprint $table) {
            $table->comment('倉庫からの廃棄履歴。受付番号で同じ操作の二重減算を防ぐ');
            $table->id();
            $table->foreignId('user_id')->comment('廃棄した所有者')->constrained()->cascadeOnDelete();
            $table->uuid('reference')->comment('確認した廃棄操作の受付番号');
            $table->foreignId('item_id')->comment('廃棄した品目')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('instance_id')->nullable()->comment('廃棄済み装備の個体ID。スタック品はNULL');
            $table->unsignedBigInteger('quantity')->comment('廃棄した数量');
            $table->timestamp('discarded_at')->comment('廃棄を確定した日時');
            $table->unique(['user_id', 'reference']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_discards');
        Schema::table('items', fn (Blueprint $table) => $table->dropColumn('is_discardable'));
    }
};

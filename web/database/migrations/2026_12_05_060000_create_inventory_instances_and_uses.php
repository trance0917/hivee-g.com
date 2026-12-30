<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $t) {
            $t->enum('rarity', ['normal', 'rare', 'super_rare', 'epic'])->default('normal')->comment('持ち物画面に表示する品目のグレード');
        });
        Schema::create('equipment_instances', function (Blueprint $t) {
            $t->comment('装備の現物。携行者と装着枠がともにNULLなら所有者の倉庫にある。');
            $t->id();
            $t->foreignId('user_id')->comment('所有者')->constrained()->cascadeOnDelete();
            $t->foreignId('item_id')->comment('品目')->constrained()->restrictOnDelete();
            $t->foreignId('carrier_id')->nullable()->comment('荷物として運搬中の妖精')->constrained('characters')->cascadeOnDelete();
            $t->foreignId('equipment_id')->nullable()->unique()->comment('装着中の部位レコード')->constrained('character_equipment')->nullOnDelete();
            $t->index(['user_id', 'carrier_id', 'equipment_id', 'item_id'], 'equipment_placement');
        });
        Schema::table('consumable_effects', function (Blueprint $t) {
            $t->unsignedInteger('duration_seconds')->nullable()->comment('時間制ユーザー効果の有効秒数。永久拡張・収穫効果はNULL');
        });
        Schema::create('inventory_uses', function (Blueprint $t) {
            $t->comment('倉庫からの使用履歴。使用時の効果と期限を保存し、期間効果の付与記録を兼ねる。');
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->uuid('reference')->comment('1回の使用操作を識別する再送用ID');
            $t->foreignId('item_id')->constrained()->restrictOnDelete();
            $t->string('effect_code', 64)->comment('使用時点の効果');
            $t->unsignedInteger('value')->comment('使用時点の効果量');
            $t->timestamp('used_at')->comment('効果開始日時');
            $t->timestamp('expires_at')->nullable()->comment('期間効果の終了日時。永久はNULL');
            $t->unique(['user_id', 'reference']);
            $t->index(['user_id', 'effect_code', 'expires_at']);
        });
        Schema::create('inventory_grants', function (Blueprint $t) {
            $t->comment('同一の在庫配布を二重適用しないための記録');
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('grant_key', 80)->comment('配布単位の固定キー');
            $t->timestamp('granted_at')->comment('配布日時');
            $t->unique(['user_id', 'grant_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_grants');
        Schema::dropIfExists('inventory_uses');
        Schema::table('consumable_effects', fn (Blueprint $t) => $t->dropColumn('duration_seconds'));
        Schema::dropIfExists('equipment_instances');
        Schema::table('items', fn (Blueprint $t) => $t->dropColumn('rarity'));
    }
};

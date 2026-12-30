<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 旧単品欄は互換用に保持する。コインだけの配布に架空の品目を当てない。
        Schema::table('operator_gifts', function (Blueprint $t) {
            $t->unsignedBigInteger('item_id')->nullable()->change();
            if (DB::getDriverName() === 'mysql') {
                // MySQL 5.7 で次回日時の更新により作成日時が書き換わるのを防ぐ。
                $t->timestamp('created_at')->useCurrent()->change();
            }
            $t->text('message')->nullable();
            $t->unsignedInteger('coins')->default(0);
            $t->string('mode', 12)->default('now');
            $t->dateTime('starts_at')->nullable();
            $t->dateTime('next_at')->nullable()->index();
            $t->date('last_on')->nullable();
            $t->unsignedInteger('claim_minutes')->nullable();
            $t->dateTime('stopped_at')->nullable();
        });
        Schema::table('player_reward_claims', function (Blueprint $t) {
            $t->unsignedBigInteger('item_id')->nullable()->change();
        });
        Schema::create('operator_gift_items', function (Blueprint $t) {
            $t->foreignId('gift_id')->constrained('operator_gifts')->cascadeOnDelete();
            $t->foreignId('item_id')->constrained();
            $t->unsignedInteger('quantity');
            $t->primary(['gift_id', 'item_id']);
        });
        Schema::create('operator_gift_deliveries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('gift_id')->constrained('operator_gifts')->cascadeOnDelete();
            $t->uuid('reference')->unique();
            $t->dateTime('available_at');
            $t->dateTime('expires_at')->nullable();
            $t->unsignedBigInteger('last_user_id');
            $t->unique(['gift_id', 'available_at']);
        });
        // 旧配布の番号・対象範囲を引き継ぎ、既に受け取った贈り物を復活させない。
        DB::table('operator_gift_items')->insertUsing(['gift_id', 'item_id', 'quantity'],
            DB::table('operator_gifts')->select('id', 'item_id', 'quantity'));
        DB::table('operator_gift_deliveries')->insertUsing(['gift_id', 'reference', 'available_at', 'last_user_id'],
            DB::table('operator_gifts')->select('id', 'reference', 'created_at', 'last_user_id')->orderBy('id'));

        Schema::create('operator_gift_templates', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80)->unique();
            $t->json('contents')->comment('宛先と日時を含まない配布内容');
            $t->dateTime('created_at');
        });
    }

    public function down(): void
    {
        // 複数品・定期配布・無償コインの履歴は旧形式に戻せない。
        if (DB::table('operator_gifts')->whereNotNull('starts_at')->exists() || DB::table('operator_gift_templates')->exists()) {
            throw new RuntimeException('新しい配布またはテンプレートがあるため、旧形式には戻せません。');
        }
        Schema::dropIfExists('operator_gift_templates');
        Schema::dropIfExists('operator_gift_deliveries');
        Schema::dropIfExists('operator_gift_items');
        Schema::table('player_reward_claims', fn (Blueprint $t) => $t->unsignedBigInteger('item_id')->change());
        Schema::table('operator_gifts', function (Blueprint $t) {
            $t->dropIndex(['next_at']);
            $t->dropColumn(['message', 'coins', 'mode', 'starts_at', 'next_at', 'last_on', 'claim_minutes', 'stopped_at']);
            $t->unsignedBigInteger('item_id')->change();
        });
    }
};

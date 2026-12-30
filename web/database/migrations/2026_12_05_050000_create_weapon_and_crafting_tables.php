<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weapon_types', function (Blueprint $t) {
            $t->comment('武器種と追加効果を得意とする妖精の系統');
            $t->string('code', 32)->primary()->comment('武器種コード');
            $t->string('name', 32)->comment('武器種の表示名');
            $t->unsignedTinyInteger('bonus_specialty')->comment('追加効果の系統。1=狩猟、2=採集。装備制限ではない');
        });

        // SQLiteでは追加する列にCHECKと外部キーを併記できる。既存の6部位はNULLのまま有効。
        $rule = "(slot_code = 'weapon' AND weapon_type_code IS NOT NULL) OR (slot_code <> 'weapon' AND weapon_type_code IS NULL)";
        if (DB::getDriverName() === 'sqlite') {
            DB::statement("ALTER TABLE equipment_definitions ADD COLUMN weapon_type_code VARCHAR(32) REFERENCES weapon_types(code) CHECK ($rule)");
        } else {
            Schema::table('equipment_definitions', function (Blueprint $t) {
                $t->string('weapon_type_code', 32)->nullable()->comment('武器枠の武器種。他部位はNULL');
                $t->foreign('weapon_type_code')->references('code')->on('weapon_types')->restrictOnDelete();
            });
            DB::statement("ALTER TABLE equipment_definitions ADD CONSTRAINT equip_weapon_slot CHECK ($rule)");
        }

        Schema::create('weapon_type_effects', function (Blueprint $t) {
            $t->comment('武器種の得意系統だけに加算する効果');
            $t->id();
            $t->string('weapon_type_code', 32)->comment('効果を共有する武器種');
            $t->foreign('weapon_type_code')->references('code')->on('weapon_types')->cascadeOnDelete();
            $t->string('stat_code', 48)->comment('効果の対象能力');
            $t->enum('operation', ['add', 'percent', 'percentage_points'])->comment('装備基本効果と共通の演算');
            $t->decimal('value', 12, 4)->comment('効果量。percentの5は5%');
            $t->unique(['weapon_type_code', 'stat_code', 'operation']);
        });
        Schema::create('craft_recipes', function (Blueprint $t) {
            $t->comment('倉庫の材料を使う製作レシピ');
            $t->id();
            $t->string('code', 64)->unique()->comment('レシピの固定コード');
            $t->foreignId('output_item_id')->comment('完成品')->constrained('items')->restrictOnDelete();
            $t->unsignedInteger('output_quantity')->default(1)->comment('1回の完成数');
        });
        Schema::create('craft_recipe_ingredients', function (Blueprint $t) {
            $t->comment('製作に必要な品目と個数。材料は全カテゴリに対応');
            $t->foreignId('recipe_id')->comment('レシピ')->constrained('craft_recipes')->cascadeOnDelete();
            $t->foreignId('item_id')->comment('消費する材料')->constrained('items')->restrictOnDelete();
            $t->unsignedInteger('quantity')->comment('1回に使う個数');
            $t->primary(['recipe_id', 'item_id']);
        });
        Schema::create('craft_receipts', function (Blueprint $t) {
            $t->comment('確定済み製作の記録。同一依頼による材料の二重消費を防ぐ');
            $t->id();
            $t->foreignId('user_id')->comment('製作者')->constrained()->cascadeOnDelete();
            $t->uuid('reference')->comment('操作単位の取引番号');
            $t->foreignId('recipe_id')->comment('使用したレシピ')->constrained('craft_recipes')->restrictOnDelete();
            $t->foreignId('item_id')->comment('確定時の完成品')->constrained()->restrictOnDelete();
            $t->unsignedInteger('quantity')->comment('確定時の完成個数');
            $t->timestamp('created_at')->comment('製作日時');
            $t->unique(['user_id', 'reference']);
        });
    }

    public function down(): void
    {
        if (DB::table('craft_receipts')->exists() || DB::table('equipment_definitions')->whereNotNull('weapon_type_code')->exists()) {
            throw new RuntimeException('製作履歴または登録中の武器があるため、武器マスタを保持します。');
        }
        Schema::dropIfExists('craft_receipts');
        Schema::dropIfExists('craft_recipe_ingredients');
        Schema::dropIfExists('craft_recipes');
        Schema::dropIfExists('weapon_type_effects');
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE equipment_definitions DROP COLUMN weapon_type_code');
        } else {
            // MySQL 5.7はCHECK構文を受け付けるが保存しない。存在する環境でのみ解除する。
            $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())->where('TABLE_NAME', 'equipment_definitions')
                ->where('CONSTRAINT_NAME', 'equip_weapon_slot')->where('CONSTRAINT_TYPE', 'CHECK')->exists();
            if ($hasCheck) {
                $drop = DB::connection()->isMaria() ? 'DROP CONSTRAINT' : 'DROP CHECK';
                DB::statement("ALTER TABLE equipment_definitions $drop equip_weapon_slot");
            }
            Schema::table('equipment_definitions', fn (Blueprint $t) => $t->dropForeign(['weapon_type_code']));
            Schema::table('equipment_definitions', fn (Blueprint $t) => $t->dropColumn('weapon_type_code'));
        }
        Schema::dropIfExists('weapon_types');
    }
};

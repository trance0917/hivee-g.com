<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('terrain_harvest_items', 'specialty_key')) {
            Schema::table('terrain_harvest_items', function (Blueprint $table): void {
                $table->unsignedTinyInteger('specialty')->nullable()->comment('収穫系統。1＝狩猟、2＝採集、NULL＝共通')->change();
                $table->enum('rarity', ['normal', 'rare', 'super_rare', 'epic'])
                    ->comment('全地形共通の抽選で選ばれるレアリティ')->change();
            });

            // UNIQUEはNULL同士を同じ値と見なさないため、索引には共通枠を0として登録する。
            Schema::table('terrain_harvest_items', fn (Blueprint $table) =>
                $table->unsignedTinyInteger('specialty_key')->virtualAs('COALESCE(specialty, 0)'));
        }
        if (! Schema::hasIndex('terrain_harvest_items', 'terrain_harvest_slot_scope_unique')) {
            Schema::table('terrain_harvest_items', fn (Blueprint $table) =>
                $table->unique(['terrain_code', 'specialty_key', 'rarity'], 'terrain_harvest_slot_scope_unique'));
        }

        if (! Schema::hasColumn('terrains', 'epic_item_id')) {
            return;
        }

        DB::table('terrain_harvest_items')->insertUsing(
            ['terrain_code', 'specialty', 'rarity', 'item_id'],
            DB::table('terrains as terrain')
                ->selectRaw("terrain.code, NULL, 'epic', terrain.epic_item_id")
                ->whereNotNull('terrain.epic_item_id')
                ->whereNotExists(function ($query): void {
                    $query->selectRaw('1')->from('terrain_harvest_items as slot')
                        ->whereColumn('slot.terrain_code', 'terrain.code')
                        ->whereNull('slot.specialty')->where('slot.rarity', 'epic');
                }),
        );
        $hasLegacyForeignKey = collect(Schema::getForeignKeys('terrains'))
            ->contains('columns', ['epic_item_id']);
        Schema::table('terrains', function (Blueprint $table) use ($hasLegacyForeignKey): void {
            if ($hasLegacyForeignKey) {
                $table->dropForeign(['epic_item_id']);
            }
            $table->dropColumn('epic_item_id');
        });
    }

    public function down(): void
    {
        Schema::table('terrains', fn (Blueprint $table) => $table->foreignId('epic_item_id')->nullable()
            ->comment('狩猟・採集共通の地形別エピック品目ID。NULLは未設定')
            ->constrained('items')->restrictOnDelete());

        DB::transaction(function (): void {
            $epics = DB::table('terrain_harvest_items')->whereNull('specialty')->where('rarity', 'epic');
            foreach ($epics->get(['terrain_code', 'item_id']) as $epic) {
                DB::table('terrains')->where('code', $epic->terrain_code)->update(['epic_item_id' => $epic->item_id]);
            }
            $epics->delete();
        });

        Schema::table('terrain_harvest_items', function (Blueprint $table): void {
            $table->dropUnique('terrain_harvest_slot_scope_unique');
            $table->dropColumn('specialty_key');
        });
        Schema::table('terrain_harvest_items', function (Blueprint $table): void {
            $table->unsignedTinyInteger('specialty')->comment('収穫系統。1＝狩猟、2＝採集')->change();
            $table->enum('rarity', ['normal', 'rare', 'super_rare'])
                ->comment('全地形共通の抽選で選ばれるレアリティ')->change();
        });
    }
};

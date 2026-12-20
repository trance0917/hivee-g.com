<?php

use App\Services\Bosses\Catalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 既存妖精はNULLなら満タン。全件の初期化や毎分の書き込みは不要。
        Schema::table('characters', function (Blueprint $t) {
            $t->unsignedBigInteger('boss_sortie_id')->nullable()->index();
            $t->unsignedInteger('hp_units')->nullable()->comment('HPの百分の一単位');
            $t->unsignedBigInteger('hp_since')->nullable();
            $t->unsignedInteger('hp_revision')->default(0);
        });
        Schema::create('boss_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('village_id')->constrained();
            $t->json('rules');
            foreach (['visible_at', 'starts_at', 'ends_at'] as $field) {
                $t->unsignedBigInteger($field);
            }
            $t->unsignedInteger('period');
            $t->unsignedInteger('hp');
            $t->unsignedBigInteger('next_at')->nullable()->index();
            $t->unsignedBigInteger('ended_at')->nullable();
            $t->index(['village_id', 'ended_at', 'ends_at']);
            $t->index(['ended_at', 'visible_at']);
        });
        Schema::create('boss_sorties', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id')->constrained('boss_events');
            $t->foreignId('user_id')->constrained();
            $t->foreignId('character_id')->constrained();
            $t->unsignedBigInteger('home_id')->nullable();
            $t->uuid('reference')->unique();
            $t->json('stats');
            $t->json('auto_return')->nullable()->comment('将来の自動帰還条件。未設定なら手動のみ');
            $t->unsignedBigInteger('sent_at');
            $t->unsignedBigInteger('arrives_at');
            $t->unsignedBigInteger('returns_at')->nullable();
            $t->unsignedBigInteger('settled_at')->nullable();
            $t->string('reason', 20)->nullable();
            $t->boolean('lost')->default(false);
            $t->unsignedInteger('hp');
            $t->unsignedTinyInteger('hit_limit');
            $t->unsignedInteger('revision')->default(0);
            $t->unsignedInteger('damage')->default(0);
            $t->unsignedBigInteger('xp')->default(0);
            $t->json('last_round')->nullable();
            $t->index(['event_id', 'returns_at', 'arrives_at']);
            $t->index(['event_id', 'user_id', 'character_id']);
            $t->index(['user_id', 'event_id']);
            $t->index(['settled_at', 'returns_at']);
        });
        Schema::create('boss_rounds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id')->constrained('boss_events');
            $t->unsignedBigInteger('scheduled_at');
            $t->json('result');
            $t->unique(['event_id', 'scheduled_at']);
        });
        Schema::create('boss_payouts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id')->constrained('boss_events');
            $t->foreignId('user_id')->constrained();
            $t->json('rewards')->nullable();
            $t->unsignedBigInteger('paid_at')->nullable()->index();
            $t->unique(['event_id', 'user_id']);
        });
        Schema::create('boss_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id')->constrained('boss_events');
            $t->foreignId('user_id')->nullable()->constrained();
            $t->string('body', 150);
            $t->unsignedBigInteger('sent_at');
            $t->index(['event_id', 'id']);
        });
        $categories = DB::table('item_categories')->pluck('id', 'code');
        foreach (Catalog::goods() as $code => [$name,$category,$rarity,$description]) {
            DB::table('items')->insertOrIgnore(compact('code', 'name', 'description', 'rarity') + ['category_id' => $categories[$category], 'unit_weight' => 10]);
        }
        foreach (DB::table('items')->whereIn('code', ['twig_bow', 'amber_sword', 'bud_staff', 'leaf_sickle'])->pluck('id') as $id) {
            DB::table('equipment_effects')->insert(['item_id' => $id, 'stat_code' => 'boss_attack_pct', 'operation' => 'add', 'value' => 10]);
        }
    }

    public function down(): void
    {
        // 所有済みのアイテムは削除しない。
        DB::table('equipment_effects')->where('stat_code', 'boss_attack_pct')->whereIn('item_id', DB::table('items')->select('id')->whereIn('code', ['twig_bow', 'amber_sword', 'bud_staff', 'leaf_sickle']))->delete();
        foreach (['messages', 'payouts', 'rounds', 'sorties', 'events'] as $suffix) {
            Schema::dropIfExists('boss_'.$suffix);
        }
        Schema::table('characters', function (Blueprint $t) {
            $t->dropIndex(['boss_sortie_id']);
            $t->dropColumn(['boss_sortie_id', 'hp_units', 'hp_since', 'hp_revision']);
        });
    }
};

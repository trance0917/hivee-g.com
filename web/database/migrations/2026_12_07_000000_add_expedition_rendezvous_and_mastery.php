<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('harvest_expedition_members', function (Blueprint $t) {
            $t->foreignId('home_id')->nullable()->constrained('villages');
            $t->json('route')->nullable()->comment('この妖精の駐屯地から狩場への往復経路');
            $t->timestamp('departed_at')->nullable();
            $t->timestamp('arrives_at')->nullable();
            $t->timestamp('returns_at')->nullable();
            $t->timestamp('settled_at')->nullable();
            $t->unsignedSmallInteger('personal_start_bps')->nullable();
            $t->unsignedSmallInteger('tree_start_bps')->nullable();
            $t->unsignedInteger('stay_seconds')->nullable();
            $t->unsignedSmallInteger('personal_gain_bps')->nullable()->comment('実際に加算した個人熟練度。100で1ポイント、NULLは未計上');
            $t->unsignedSmallInteger('tree_gain_bps')->nullable()->comment('出発時の所属村への実貢献。上限超過分を除く');
            $t->index(['home_id','user_id'], 'harvest_contributor');
        });
        Schema::create('village_mastery_contributions', function (Blueprint $t) {
            $t->foreignId('home_id')->constrained('villages')->cascadeOnDelete();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->unsignedBigInteger('contribution_bps')->default(0)->comment('この村の全狩場への実貢献の累計');
            $t->primary(['home_id', 'user_id']);
        });
        foreach (['user_hunting_masteries' => ['user_id', 'users'], 'village_hunting_masteries' => ['home_id', 'villages']] as $table => [$owner, $parent]) {
            Schema::create($table, function (Blueprint $t) use ($owner, $parent) {
                $t->foreignId($owner)->constrained($parent)->cascadeOnDelete();
                $t->foreignId('target_id')->constrained('villages')->cascadeOnDelete();
                $t->unsignedBigInteger('harvest_count')->default(0)->comment('この狩場で収穫した参加妖精の延べ数');
                $t->unsignedSmallInteger('mastery_bps')->default(0)->comment('狩場熟練度。10000で100%');
                $t->primary([$owner, 'target_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('village_mastery_contributions');
        Schema::dropIfExists('village_hunting_masteries');
        Schema::dropIfExists('user_hunting_masteries');
        Schema::table('harvest_expedition_members', function (Blueprint $t) {
            $t->dropIndex('harvest_contributor');
            $t->dropConstrainedForeignId('home_id');
            $t->dropColumn(['route','departed_at','arrives_at','returns_at','settled_at','stay_seconds','personal_start_bps','tree_start_bps','personal_gain_bps','tree_gain_bps']);
        });
    }
};

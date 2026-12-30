<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 返信は管理者が行う。問い合わせ本文と個人情報を通知や公開APIに載せない。
        Schema::create('support_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('email', 254);
            $t->string('category', 24);
            $t->string('reference', 100)->nullable()->index();
            $t->text('body');
            $t->string('status', 16)->default('open');
            $t->timestamps();
            $t->index(['status', 'id']);
        });
        Schema::create('operator_gifts', function (Blueprint $t) {
            $t->id();
            $t->uuid('reference')->unique();
            $t->string('title', 80);
            $t->foreignId('user_id')->nullable()->constrained();
            $t->unsignedBigInteger('last_user_id')->comment('全員配布時の対象上限');
            $t->foreignId('item_id')->constrained();
            $t->unsignedInteger('quantity');
            $t->timestamp('created_at');
        });
        Schema::create('player_reward_claims', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained();
            $t->string('reward_key', 80);
            $t->foreignId('item_id')->constrained();
            $t->unsignedInteger('quantity');
            $t->timestamp('created_at');
            $t->unique(['user_id', 'reward_key']);
        });
        // 称号・勲章の獲得記録は将来用。付与条件やプロフィール表示はまだ有効化しない。
        Schema::create('honors', function (Blueprint $t) {
            $t->id();
            $t->string('code', 64)->unique();
            $t->enum('kind', ['title', 'medal']);
            $t->string('name', 80);
            $t->json('criteria')->nullable();
        });
        Schema::create('user_honors', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained();
            $t->foreignId('honor_id')->constrained('honors');
            $t->timestamp('earned_at');
            $t->primary(['user_id', 'honor_id']);
        });
        Schema::table('harvest_expedition_members', fn (Blueprint $t) => $t->index(['user_id', 'settled_at'], 'quest_returns'));
        Schema::table('spirit_tree_events', fn (Blueprint $t) => $t->index(['user_id', 'kind', 'created_at'], 'quest_offerings'));
    }

    public function down(): void
    {
        Schema::table('spirit_tree_events', fn (Blueprint $t) => $t->dropIndex('quest_offerings'));
        Schema::table('harvest_expedition_members', fn (Blueprint $t) => $t->dropIndex('quest_returns'));
        foreach (['user_honors', 'honors', 'player_reward_claims', 'operator_gifts', 'support_requests'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

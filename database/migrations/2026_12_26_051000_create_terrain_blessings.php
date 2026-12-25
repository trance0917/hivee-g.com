<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 祝福は通常の倉庫・クラフト素材。未指定の報酬を勝手に配布しない。
        $category = DB::table('item_categories')->where('code', 'harvest')->sole()->id;
        $materials = DB::table('terrains')->orderBy('code')->get()->map(fn ($terrain) => [
            'code' => 'blessing_'.$terrain->code, 'category_id' => $category, 'name' => $terrain->name.'の祝福',
            'description' => '精霊樹への奉納で授かる、'.$terrain->name.'の力を宿したクラフト素材。',
            'rarity' => 'normal', 'unit_weight' => 10,
        ])->all();
        DB::table('items')->insertOrIgnore($materials);

        Schema::create('blessing_rewards', function (Blueprint $table) {
            $table->unsignedSmallInteger('threshold')->primary()->comment('祝福1種類ごとの累計獲得数');
            $table->foreignId('item_id')->nullable()->constrained('items')->restrictOnDelete();
            $table->unsignedSmallInteger('quantity')->default(1);
        });
        foreach ([10, 30, 50, 100, 200, 500] as $threshold) {
            DB::table('blessing_rewards')->insert(compact('threshold'));
        }
        Schema::create('user_blessings', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
            $table->unsignedBigInteger('total')->comment('奉納で授かった数。倉庫から減らしても維持');
            $table->json('awarded')->comment('付与済みの段階ごとに品目・数量・奉納受付番号を保持');
            $table->primary(['user_id', 'item_id']);
        });
        Schema::table('spirit_tree_events', fn (Blueprint $table) => $table->json('blessings')->nullable()
            ->comment('奉納の再送時に同じ祝福と累計報酬を返すための明細'));
    }

    public function down(): void
    {
        Schema::table('spirit_tree_events', fn (Blueprint $table) => $table->dropColumn('blessings'));
        Schema::dropIfExists('user_blessings');
        Schema::dropIfExists('blessing_rewards');
        // 既に倉庫にある素材は削除しない。
    }
};

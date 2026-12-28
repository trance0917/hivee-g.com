<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 同じ連番の通常発言と討伐発言を混同せず、元の発言が物理削除されたときは一緒に消す。
        foreach (['chat', 'boss'] as $source) {
            Schema::create($source.'_message_reactions', function (Blueprint $table) use ($source) {
                $table->foreignId('message_id')->constrained($source.'_messages')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('reaction', 16)->comment('リアクションの種類。絵文字は画面で対応付ける');
                // 連打や複数端末の同時操作でも、1発言に対する本人の反応は1件だけ。
                $table->primary(['message_id', 'user_id']);
                $table->index('user_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('boss_message_reactions');
        Schema::dropIfExists('chat_message_reactions');
    }
};

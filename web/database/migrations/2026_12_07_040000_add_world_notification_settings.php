<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('notification_preferences')->nullable()->comment('端末共通のプッシュ通知とメールの配信設定');
        });
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->timestamp('recipient_read_at')->nullable()->comment('個人チャットを受信者が初めて表示した日時');
            $table->timestamp('mail_due_at')->nullable()->index()->comment('未読メール配信予定日時。対象外・処理済みはNULL');
        });
        Schema::table('notifications', function (Blueprint $table) {
            $table->timestamp('mail_due_at')->nullable()->index()->comment('お知らせメール配信予定日時。対象外・処理済みはNULL');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex(['mail_due_at']);
            $table->dropColumn('mail_due_at');
        });
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropIndex(['mail_due_at']);
            $table->dropColumn(['recipient_read_at', 'mail_due_at']);
        });
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('notification_preferences'));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('characters', function (Blueprint $table): void {
            $table->foreignId('destination_village_id')->nullable()->comment('移動先の村。駐屯中はNULL')
                ->constrained('villages')->restrictOnDelete();
            $table->dateTime('departed_at')->nullable()->comment('現在の移動の出発時刻');
            $table->dateTime('arrives_at')->nullable()->index()->comment('到着予定時刻。到着処理後はNULL');
        });
    }

    public function down(): void
    {
        Schema::table('characters', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('destination_village_id');
            $table->dropIndex(['arrives_at']);
            $table->dropColumn(['departed_at', 'arrives_at']);
        });
    }
};

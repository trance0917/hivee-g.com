<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->renameItems('蔵ひらきの鍵', '村渡りの羽根');
    }

    public function down(): void
    {
        $this->renameItems('倉庫拡張券', '村移籍時間リセットチケット');
    }

    private function renameItems(string $warehouse, string $transfer): void
    {
        DB::transaction(function () use ($warehouse, $transfer) {
            DB::table('items')->where('code', 'warehouse_expansion_ticket')->update(['name' => $warehouse]);
            DB::table('items')->where('code', 'village_transfer_reset_ticket')->update(['name' => $transfer]);
        });
    }
};

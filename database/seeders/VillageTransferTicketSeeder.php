<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\WarehouseStock;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class VillageTransferTicketSeeder extends Seeder
{
    public function run(): void
    {
        abort_unless(app()->environment(['local', 'testing']), 403);
        DB::transaction(function () {
            $owner = User::query()->lockForUpdate()->findOrFail(53);
            $grant = ['user_id' => $owner->id, 'grant_key' => 'village-transfer-reset-demo-v1'];
            if (DB::table('inventory_grants')->where($grant)->exists()) {
                return;
            }

            $ticket = DB::table('items')->where('code', 'village_transfer_reset_ticket')->sole();
            WarehouseStock::change($owner->id, $ticket->id, 10);
            DB::table('inventory_grants')->insert($grant + ['granted_at' => now()]);
        }, 3);
    }
}

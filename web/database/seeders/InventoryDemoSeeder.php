<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\WarehouseStock;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class InventoryDemoSeeder extends Seeder
{
    public function run(): void
    {
        // 開発用の実在アカウントへの明示的な配布。通常の DatabaseSeeder には含めない。
        if (!app()->environment(['local', 'testing'])) {
            throw new \RuntimeException('インベントリの見本配布は開発・テスト用です。');
        }
        DB::transaction(function () {
            $owner = User::query()->lockForUpdate()->findOrFail(53);
            $key = ['user_id' => $owner->id, 'grant_key' => 'inventory-demo-v1'];
            if (DB::table('inventory_grants')->where($key)->exists()) {
                return;
            }
            // 通貨廃止後も配布済みキーは変えず、既存ユーザーへの残りの品の再配布を防ぐ。
            $stock = ['rice' => 48, 'akebi' => 4, 'white_strawberry' => 2,
                'windbound_susuki' => 1, 'twin_harvest_bell' => 3, 'warehouse_expansion_ticket' => 2,
                'twig_bow' => 2, 'amber_sword' => 1, 'bud_staff' => 1, 'leaf_sickle' => 1];
            foreach ($stock as $code => $quantity) {
                $item = DB::table('items')->where('code', $code)->sole();
                WarehouseStock::change($owner->id, $item->id, $quantity);
            }
            DB::table('inventory_grants')->insert($key + ['granted_at' => now()]);
        }, 3);
    }
}

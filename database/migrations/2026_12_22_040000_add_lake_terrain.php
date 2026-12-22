<?php

use Database\Migrations\Support\AddTerrainHarvests;

require_once __DIR__.'/support/AddTerrainHarvests.php';

return new class extends AddTerrainHarvests
{
    public function up(): void
    {
        // 湖は水上を通行・収穫でき、村の周囲に含められる。前の6地形の編入制限は適用しない。
        $catalog = json_decode(file_get_contents(database_path('data/2026_12_22_lake_terrain.json')), true, flags: JSON_THROW_ON_ERROR);
        $lake = $catalog['lake']['terrain'] ?? [];
        if (array_keys($catalog) !== ['lake'] || ($lake['can_pass'] ?? null) !== true
            || ($lake['is_developable'] ?? null) !== false || ($lake['is_territory_eligible'] ?? null) !== true) {
            throw new RuntimeException('湖の地形コードと通行・開村・周囲の設定を確認してください。');
        }

        $this->registerTerrains($catalog);
    }
};

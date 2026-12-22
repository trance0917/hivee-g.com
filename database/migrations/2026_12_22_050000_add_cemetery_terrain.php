<?php

use Database\Migrations\Support\AddTerrainHarvests;

require_once __DIR__.'/support/AddTerrainHarvests.php';

return new class extends AddTerrainHarvests
{
    public function up(): void
    {
        // 墓地は湖と同様に通行・収穫と周囲への編入を許可し、開村・駐屯は既定で不可とする。
        $catalog = json_decode(file_get_contents(database_path('data/2026_12_22_cemetery_terrain.json')), true, flags: JSON_THROW_ON_ERROR);
        $terrain = $catalog['cemetery']['terrain'] ?? [];
        if (array_keys($catalog) !== ['cemetery'] || ($terrain['can_pass'] ?? null) !== true
            || ($terrain['is_developable'] ?? null) !== false || ($terrain['is_territory_eligible'] ?? null) !== true) {
            throw new RuntimeException('墓地の地形コードと通行・開村・周囲の設定を確認してください。');
        }

        $this->registerTerrains($catalog);
    }
};

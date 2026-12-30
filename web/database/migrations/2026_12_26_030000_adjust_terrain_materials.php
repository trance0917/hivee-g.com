<?php

use Database\Migrations\Support\RefreshTerrainMaterials;

require_once __DIR__.'/support/RefreshTerrainMaterials.php';

return new class extends RefreshTerrainMaterials
{
    protected function changes(): array
    {
        // 42枠の変更後を起点にして、海のクロマグロと渓谷の魚の卵も差し替える。
        $changes = json_decode(file_get_contents(database_path('data/2026_12_26_harvest_materials_followup.json')), true, flags: JSON_THROW_ON_ERROR);
        // 芽吹きの杖は平地の採集ノーマルの品目IDを維持し、引き続き同じ枠の素材を2個使う。
        if (count($changes) !== 6) {
            throw new RuntimeException('地形収穫品の差し替え定義の件数を確認してください。');
        }

        return $changes;
    }
};

<?php

use Database\Migrations\Support\RefreshTerrainMaterials;

require_once __DIR__.'/support/RefreshTerrainMaterials.php';

return new class extends RefreshTerrainMaterials
{
    protected function changes(): array
    {
        // 前回の素材化を適用した状態を起点にする。雪原の狩猟レアは既に「白うさぎの毛皮」。
        $changes = json_decode(file_get_contents(database_path('data/2026_12_26_harvest_materials.json')), true, flags: JSON_THROW_ON_ERROR);
        // 霊峰・狩猟ノーマルのヤギの肉を含む確定分が揃ってから適用する。
        if (count($changes) !== 42) {
            throw new RuntimeException('地形収穫品の差し替え定義の件数を確認してください。');
        }

        return $changes;
    }
};

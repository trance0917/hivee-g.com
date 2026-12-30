<?php

use Database\Migrations\Support\RefreshTerrainMaterials;

require_once __DIR__.'/support/RefreshTerrainMaterials.php';

return new class extends RefreshTerrainMaterials
{
    protected function changes(): array
    {
        // キンモクセイの花・落ち角・ゼンマイ・アコヤ真珠は移動元と移動先をまとめて検証し、各枠の品目IDを維持する。
        $changes = json_decode(file_get_contents(database_path('data/2026_12_26_terrain_materials_and_epics.json')), true, flags: JSON_THROW_ON_ERROR);
        if (count($changes) !== 16 || ! isset($changes['skywind_ring'], $changes['harvest_chime'])) {
            throw new RuntimeException('霊峰と大農場の共通エピックを含む16枠の差し替え定義を確認してください。');
        }

        return $changes;
    }
};

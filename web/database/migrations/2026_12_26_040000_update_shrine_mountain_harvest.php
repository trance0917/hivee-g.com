<?php

use Database\Migrations\Support\RefreshTerrainMaterials;

require_once __DIR__.'/support/RefreshTerrainMaterials.php';

return new class extends RefreshTerrainMaterials
{
    protected function changes(): array
    {
        // 前の6枠を適用した環境でも、神社と山の採集ノーマルだけを独立して更新・復元できるようにする。
        $changes = json_decode(file_get_contents(database_path('data/2026_12_26_shrine_mountain_harvest.json')), true, flags: JSON_THROW_ON_ERROR);
        if (count($changes) !== 2 || ! isset($changes['sakaki_leaf'], $changes['bracken'])) {
            throw new RuntimeException('神社と山の採集ノーマルの差し替え定義を確認してください。');
        }

        return $changes;
    }
};

<?php

use Database\Migrations\Support\RetireTerrainHarvests;

require_once __DIR__.'/support/RetireTerrainHarvests.php';

return new class extends RetireTerrainHarvests
{
    public function up(): void
    {
        // 13地形を既に整理した環境にも適用できるよう、サービスエリアの7品だけを別の差分で扱う。
        $plan = json_decode(file_get_contents(database_path('data/2026_12_22_retired_service_area.json')), true, flags: JSON_THROW_ON_ERROR);
        if (array_keys($plan) !== ['service-area'] || $plan['service-area']['replacement'] !== 'plain') {
            throw new RuntimeException('サービスエリアの移行定義を確認してください。');
        }

        $this->retire($plan);
    }
};

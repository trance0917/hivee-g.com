<?php

use Database\Migrations\Support\RetireTerrainHarvests;

require_once __DIR__.'/support/RetireTerrainHarvests.php';

return new class extends RetireTerrainHarvests
{
    public function up(): void
    {
        // 旧環境のIDには依存しない。手動で地形だけ消した環境の未割当品も同じ一覧から回収する。
        $plan = json_decode(file_get_contents(database_path('data/2026_12_22_retired_terrains.json')), true, flags: JSON_THROW_ON_ERROR);
        if (count($plan) !== 13 || isset($plan['service-area'])) {
            throw new RuntimeException('初回移行の13地形を確認してください。');
        }

        $this->retire($plan, renamePark: true);
    }
};

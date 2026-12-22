<?php

use Database\Migrations\Support\AddTerrainHarvests;

require_once __DIR__.'/support/AddTerrainHarvests.php';

return new class extends AddTerrainHarvests
{
    private const CODES = ['trench', 'cave', 'sacred-peak', 'sanctuary', 'demon-realm', 'great-farm'];

    public function up(): void
    {
        // 地形を選べるようにするだけで、配置済みのマスや村の個別設定は変更しない。
        $catalog = json_decode(file_get_contents(database_path('data/2026_12_22_fantasy_terrains.json')), true, flags: JSON_THROW_ON_ERROR);
        if (count($catalog) !== count(self::CODES) || array_diff(self::CODES, array_keys($catalog))) {
            throw new RuntimeException('追加する6地形のコードを確認してください。');
        }

        // 後続の湖をこの差分に含めず、従来の6地形だけを登録する。
        $this->registerTerrains($catalog);
    }
};

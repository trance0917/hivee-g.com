<?php

namespace App\Enums;

/** 抽選率と限定在庫は必ず同じ収穫方法の組で参照する。 */
enum VillageDropSource: string
{
    case Fairy = 'fairy';
    case Gps = 'gps';

    public function ratesTable(): string
    {
        return match ($this) {
            self::Fairy => 'village_special_drop_tables',
            self::Gps => 'village_gps_drop_tables',
        };
    }

    public function itemsTable(): string
    {
        return match ($this) {
            self::Fairy => 'village_special_drop_items',
            self::Gps => 'village_gps_drop_items',
        };
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class EquipmentInstance extends Model
{
    public $timestamps = false;

    /** 装着中の個体と妖精の荷物は、ユーザーの倉庫容量に数えない。 */
    public function scopeStored(Builder $query, int $owner): Builder
    {
        return $query->where('equipment_instances.user_id', $owner)->whereNull('carrier_id')->whereNull('equipment_id');
    }

    public static function grant(int $owner, int $item, int $quantity, ?int $carrier = null): void
    {
        $values = ['user_id' => $owner, 'item_id' => $item, 'carrier_id' => $carrier];
        for ($left = $quantity; $left > 0; $left -= 200) {
            static::insert(array_fill(0, min(200, $left), $values));
        }
    }
}

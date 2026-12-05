<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WeaponTypeEffect extends Model
{
    public $timestamps = false;

    public function weaponType(): BelongsTo
    {
        return $this->belongsTo(WeaponType::class, 'weapon_type_code', 'code');
    }
}

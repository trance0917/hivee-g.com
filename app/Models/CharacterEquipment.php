<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/** 妖精が1つの部位に装着している品目。 */
class CharacterEquipment extends Pivot
{
    public $timestamps = false;

    public $incrementing = true;

    protected $table = 'character_equipment';

    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}

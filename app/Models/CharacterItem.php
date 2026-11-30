<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/** 妖精のカバンにある1品目と個数。単体重量は品目マスタから参照する。 */
class CharacterItem extends Pivot
{
    public $timestamps = false;

    public $incrementing = true;

    protected $table = 'character_items';

    protected function casts(): array
    {
        return ['quantity' => 'integer'];
    }

    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}

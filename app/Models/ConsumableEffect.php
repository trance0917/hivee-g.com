<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 消費品を使ったときに発動する効果と効果量。 */
class ConsumableEffect extends Model
{
    public $timestamps = false;

    protected $fillable = ['effect_code', 'value'];

    protected function casts(): array
    {
        return ['value' => 'integer'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 装備1品に付く効果。効果量はDBと同じ小数4桁で扱う。 */
class EquipmentEffect extends Model
{
    public $timestamps = false;

    protected $fillable = ['stat_code', 'operation', 'value'];

    protected function casts(): array
    {
        return ['value' => 'decimal:4'];
    }

    public function equipmentDefinition(): BelongsTo
    {
        return $this->belongsTo(EquipmentDefinition::class, 'item_id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 品目の装備部位と所属セット。品目IDをそのまま主キーに使う。 */
class EquipmentDefinition extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'item_id';

    protected $fillable = ['slot_code', 'set_id'];

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'item_id');
    }

    public function equipmentSet(): BelongsTo
    {
        return $this->belongsTo(EquipmentSet::class, 'set_id');
    }

    public function effects(): HasMany
    {
        return $this->hasMany(EquipmentEffect::class, 'item_id');
    }
}

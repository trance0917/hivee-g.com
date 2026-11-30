<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 同じセットに属する装備と、必要部位数ごとの効果。 */
class EquipmentSet extends Model
{
    public $timestamps = false;

    protected $fillable = ['code', 'name'];

    public function equipmentDefinitions(): HasMany
    {
        return $this->hasMany(EquipmentDefinition::class, 'set_id');
    }

    public function effects(): HasMany
    {
        return $this->hasMany(EquipmentSetEffect::class, 'set_id');
    }
}

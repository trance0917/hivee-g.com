<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Item extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['unit_weight' => 'integer', 'shop_price_coins' => 'integer', 'is_discardable' => 'boolean'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ItemCategory::class, 'category_id');
    }

    public function harvestSlots(): HasMany
    {
        return $this->hasMany(TerrainHarvestItem::class);
    }

    public function consumableEffects(): HasMany
    {
        return $this->hasMany(ConsumableEffect::class);
    }

    /** 装備品だけが持つ部位・セット情報。 */
    public function equipmentDefinition(): HasOne
    {
        return $this->hasOne(EquipmentDefinition::class);
    }
}

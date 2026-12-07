<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class ShopGacha extends Model
{
    public $timestamps = false;
    protected $fillable = ['name', 'price', 'position', 'is_active', 'starts_on', 'ends_on'];

    public function prizes(): BelongsToMany
    {
        return $this->belongsToMany(Item::class, 'shop_gacha_prizes', 'gacha_id', 'item_id')
            ->withPivot('chance_bp', 'position')->orderByPivot('position')->orderBy('items.id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class ShopBundle extends Model
{
    public $timestamps = false;
    protected $fillable = ['code', 'name', 'price', 'note', 'starts_on', 'ends_on', 'purchase_limit', 'is_active'];

    protected function casts(): array
    {
        return ['price' => 'integer', 'purchase_limit' => 'integer', 'is_active' => 'boolean'];
    }

    public function items(): BelongsToMany
    {
        return $this->belongsToMany(Item::class, 'shop_bundle_items', 'bundle_id', 'item_id')
            ->withPivot('quantity', 'position')->orderByPivot('position');
    }
}

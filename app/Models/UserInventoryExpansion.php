<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 購入や拡張券によって実際に付与された倉庫の増枠履歴。 */
class UserInventoryExpansion extends Model
{
    public $timestamps = false;

    protected $fillable = ['added_quantity', 'source_type', 'grant_key', 'granted_at'];

    protected function casts(): array
    {
        return ['added_quantity' => 'integer', 'granted_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

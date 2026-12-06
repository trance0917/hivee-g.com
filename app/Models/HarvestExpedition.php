<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HarvestExpedition extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['route' => 'array', 'next_at' => 'immutable_datetime', 'departed_at' => 'immutable_datetime',
        'harvest_at' => 'immutable_datetime', 'return_at' => 'immutable_datetime'];

    public function members(): HasMany
    {
        return $this->hasMany(HarvestExpeditionMember::class, 'expedition_id')->where('cancelled', false)->orderBy('id');
    }

    public function origin()
    {
        return $this->belongsTo(Village::class, 'origin_id');
    }

    public function target()
    {
        return $this->belongsTo(Village::class, 'target_id');
    }
}

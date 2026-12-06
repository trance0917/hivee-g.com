<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HarvestExpeditionMember extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['supplies' => 'array', 'equipment' => 'array', 'rewards' => 'array', 'host' => 'boolean',
        'cancelled' => 'boolean', 'level' => 'integer', 'specialty' => 'integer'];

    public function fairy()
    {
        return $this->belongsTo(Character::class, 'character_id');
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    public function expedition()
    {
        return $this->belongsTo(HarvestExpedition::class, 'expedition_id');
    }
}

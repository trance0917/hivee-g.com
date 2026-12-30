<?php

namespace App\Models;

use App\Enums\CharacterSpecialty;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TerrainHarvestItem extends Model
{
    public $timestamps = false;

    protected $hidden = ['specialty_key'];

    protected function casts(): array
    {
        return ['specialty' => CharacterSpecialty::class];
    }

    public function terrain(): BelongsTo
    {
        return $this->belongsTo(Terrain::class, 'terrain_code', 'code');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}

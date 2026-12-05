<?php

namespace App\Models;

use App\Enums\CharacterSpecialty;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WeaponType extends Model
{
    protected $primaryKey = 'code';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;

    protected function casts(): array
    {
        return ['bonus_specialty' => CharacterSpecialty::class];
    }

    public function effects(): HasMany
    {
        return $this->hasMany(WeaponTypeEffect::class, 'weapon_type_code');
    }
}

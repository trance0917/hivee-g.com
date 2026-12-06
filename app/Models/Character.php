<?php

namespace App\Models;

use App\Enums\CharacterSpecialty;
use App\Models\Traits\HasExperience;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Character extends Model
{
    use HasExperience;

    protected const PROGRESSION_TABLE = 'character';

    protected $fillable = [
        'slot',
        'name',
        'specialty',
        'avatar',
    ];

    protected function casts(): array
    {
        return [
            'slot' => 'integer',
            'exp' => 'integer',
            'level' => 'integer',
            'specialty' => CharacterSpecialty::class,
            'departed_at' => 'datetime',
            'stationed_at' => 'datetime',
            'arrives_at' => 'datetime',
            'travel_path' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** カバンの重量は各品目の pivot.quantity × unit_weight の合計。 */
    public function inventoryItems(): BelongsToMany
    {
        return $this->belongsToMany(Item::class, 'character_items')
            ->using(CharacterItem::class)->withPivot('quantity');
    }

    public function carriedEquipment(): HasMany
    {
        return $this->hasMany(EquipmentInstance::class, 'carrier_id');
    }

    public function equippedItems(): BelongsToMany
    {
        return $this->belongsToMany(Item::class, 'character_equipment')
            ->using(CharacterEquipment::class)->withPivot('slot_code');
    }

    // characters.village_id は現状カラム名を維持し、ゲーム上は滞在村を表す。
    public function villages(): BelongsTo
    {
        return $this->stayVillage();
    }

    public function stayVillage(): BelongsTo
    {
        return $this->belongsTo(Village::class, 'village_id');
    }

    public function destinationVillage(): BelongsTo
    {
        return $this->belongsTo(Village::class, 'destination_village_id');
    }
}

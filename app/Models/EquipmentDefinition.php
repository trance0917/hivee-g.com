<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 品目の装備部位と所属セット。品目IDをそのまま主キーに使う。 */
class EquipmentDefinition extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'item_id';

    protected $fillable = ['slot_code', 'set_id', 'weapon_type_code'];

    protected static function booted(): void
    {
        // 開発DBのMySQL 5.7でも、武器枠と武器種を必ず対で保存する。
        static::saving(function (self $definition): void {
            if (($definition->slot_code === 'weapon') !== ($definition->weapon_type_code !== null)) {
                throw new \DomainException('武器枠には武器種が必要です。他の部位には指定できません。');
            }
        });
    }

    public function weaponType(): BelongsTo
    {
        return $this->belongsTo(WeaponType::class, 'weapon_type_code', 'code');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'item_id');
    }

    public function equipmentSet(): BelongsTo
    {
        return $this->belongsTo(EquipmentSet::class, 'set_id');
    }

    public function effects(): HasMany
    {
        return $this->hasMany(EquipmentEffect::class, 'item_id');
    }
}

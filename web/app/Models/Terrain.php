<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $code
 * @property string $name
 * @property float $movement_cost
 * @property bool $can_pass
 * @property bool|null $is_developable
 * @property bool $is_territory_eligible
 * @property-read bool $settlement_locked
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Village> $villages
 * @property-read int|null $villages_count
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Terrain newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Terrain newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Terrain query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Terrain whereCanPass($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Terrain whereCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Terrain whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Terrain whereIsDevelopable($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Terrain whereMovementCost($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Terrain whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Terrain whereUpdatedAt($value)
 * @property string $color
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Terrain whereColor($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Terrain whereSortOrder($value)
 * @mixin \Eloquent
 */
class Terrain extends Model
{
    // 通行と収穫はできるが、中心拠点・周囲の土地にできない地形。地図の一括判定でも同じ一覧を使う。
    public const NO_SETTLEMENT = ['trench', 'cave', 'sacred-peak', 'sanctuary', 'demon-realm', 'great-farm'];

    public static function prohibitsSettlement(?string $code): bool
    {
        return in_array(strtolower(trim((string) $code)), self::NO_SETTLEMENT, true);
    }

    // 管理画面には対象の地形コードを複製せず、変更できるかどうかを渡す。
    public function getSettlementLockedAttribute(): bool
    {
        return self::prohibitsSettlement($this->code);
    }

    protected $primaryKey = 'code';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    // ★Laravel 11以降の推奨：casts() メソッドで定義
    protected function casts(): array
    {
        return [
            'movement_cost' => 'float',
            'can_pass' => 'boolean',
            'is_developable' => 'boolean',
            // 川や浅瀬は中心拠点にできなくても、村の周囲には含められる。
            'is_territory_eligible' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function villages(): HasMany
    {
        return $this->hasMany(Village::class, 'terrain_code', 'code');
    }

    public function getHarvestSecondsAttribute($value): int
    {
        if ($value !== null) {
            return (int) $value;
        }

        return match ([$this->can_pass, $this->is_developable]) {
            [true, true] => 30,
            [true, false] => 60,
            [false, false] => 90,
            default => 0,
        };
    }

    /** 収穫品の名前・重量も必要な場合は harvestSlots.item を読み込む。 */
    public function harvestSlots(): HasMany
    {
        return $this->hasMany(TerrainHarvestItem::class, 'terrain_code', 'code');
    }

}

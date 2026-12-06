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

    /** 村情報のアイコン列。レア度ごとに狩猟→採集と並べ、最後に系統共通のエピックを置く。 */
    public function harvestItemPreviews(): \Illuminate\Support\Collection
    {
        return $this->harvestSlots()->toBase()
            ->join('items', 'items.id', '=', 'terrain_harvest_items.item_id')
            ->join('item_categories', 'item_categories.id', '=', 'items.category_id')
            ->orderByRaw("CASE terrain_harvest_items.rarity WHEN 'normal' THEN 1 WHEN 'rare' THEN 2 WHEN 'super_rare' THEN 3 ELSE 4 END")
            ->orderBy('specialty')
            ->select(['items.code', 'items.name', 'item_categories.code as category_code', 'specialty', 'terrain_harvest_items.rarity'])
            ->selectRaw("'terrain' as source")
            ->get();
    }
}

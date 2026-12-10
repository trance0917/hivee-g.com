<?php

namespace App\Models;

use App\Models\Traits\HasExperience;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $hex_id
 * @property string|null $name
 * @property Carbon|null $name_changed_at
 * @property string $terrain_code
 * @property int $level
 * @property int $exp
 * @property bool|null $can_pass
 * @property bool|null $is_developable
 * @property float $latitude
 * @property float $longitude
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Terrain $terrain
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Village newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Village newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Village query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Village whereCanPass($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Village whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Village whereHexId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Village whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Village whereIsDevelopable($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Village whereLatitude($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Village whereLevel($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Village whereLongitude($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Village whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Village whereExp($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Village whereTerrainCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Village whereUpdatedAt($value)
 * @property int|null $prefecture_id
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Village> $adjacentVillages
 * @property-read int|null $adjacent_villages_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\VillageNeighbor> $neighbors
 * @property-read int|null $neighbors_count
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Village wherePrefectureId($value)
 * @mixin \Eloquent
 */
class Village extends Model
{
    use HasExperience;

    protected const PROGRESSION_TABLE = 'spirit_tree';

    protected $guarded = [];

    // ★Laravel 11以降の推奨：casts() メソッド
    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'level' => 'integer',
            'exp' => 'integer',
            'name_changed_at' => 'datetime',
            'longitude' => 'float',
        ];
    }

    // 村の地形コードに対応するマスタを参照する。村名が未設定ならこの地形名を表示する。
    public function terrain(): BelongsTo
    {
        return $this->belongsTo(Terrain::class, 'terrain_code', 'code');
    }

    /** ユーザーの所属村から村人を数える。 */
    public function residents(): HasMany
    {
        return $this->hasMany(User::class, 'village_id');
    }

    public const RENAME_COOLDOWN_DAYS = 14;

    public function flagUrl(): ?string
    {
        return $this->flag_filename ? asset('storage/villages/'.$this->id.'/'.$this->flag_filename) : null;
    }

    public function namingActionFor(User $user): ?string
    {
        if ($user->village_id !== $this->id) {
            return null;
        }
        if ($this->name === null) {
            if (!$user->village_naming_pending && $this->residents()->where('village_naming_pending', true)->exists()) {
                return null;
            }

            return 'name';
        }

        $threshold = now()->subDays(30);
        if (!$user->village_joined_at || $user->village_joined_at->gt($threshold)
            || $this->name_changed_at?->gt(now()->subDays(self::RENAME_COOLDOWN_DAYS))) {
            return null;
        }

        return 'rename';
    }

    /** 妖精の滞在村から駐屯数を数える。 */
    public function stationedCharacters(): HasMany
    {
        // 移動中も村IDは出発元を指す。到着するまではどちらの村にも数えない。
        return $this->hasMany(Character::class, 'village_id')->whereHas('user')->whereNotNull('specialty')->whereNull('destination_village_id')
            ->where(fn ($q) => $q->whereNull('harvest_expedition_id')->orWhereNotNull('stationed_at'));
    }

    public function specialDropItems(): BelongsToMany
    {
        return $this->belongsToMany(Item::class, 'village_special_drop_items');
    }

    /** 地図の目印と詳細一覧で、在庫と村ごとの当選率を同じ条件で判定する。 */
    public function availableSpecialDropItems(): BelongsToMany
    {
        return $this->specialDropItems()
            ->where('remaining_quantity', '>', 0)
            ->whereExists(function ($rates) {
                $rates->selectRaw('1')->from('village_special_drop_tables as rates')
                    ->whereColumn('rates.village_id', 'village_special_drop_items.village_id')
                    ->whereRaw("CASE village_special_drop_items.rarity WHEN 'normal' THEN rates.normal_rate_bps WHEN 'rare' THEN rates.rare_rate_bps ELSE 0 END > 0");
            });
    }

    /** 入手可能な村独自アイテムを、ノーマル→レア、同じ枠では配置順に返す。 */
    public function specialDropItemPreviews(): \Illuminate\Support\Collection
    {
        return $this->availableSpecialDropItems()->toBase()
            ->join('item_categories', 'item_categories.id', '=', 'items.category_id')
            ->orderBy('village_special_drop_items.rarity')
            ->orderBy('village_special_drop_items.id')
            ->select(['items.code', 'items.name', 'items.unit_weight', 'item_categories.code as category_code', 'village_special_drop_items.rarity'])
            ->selectRaw("'village' as source, NULL as specialty")
            ->get();
    }

    /** 村選択と所属村の表示で、村名が未設定のときだけ地形名を使う。 */
    protected function displayName(): Attribute
    {
        return Attribute::get(fn () => $this->name ?? $this->terrain?->name);
    }

    // ★モダンなアクセサ定義（Attribute クラスを使用）
    // getXxxAttribute() は古い書き方なのでこちらが推奨
    // 管理者が村単位で設定した false も優先し、NULL のときだけ地形の既定値を使う。
    protected function canPass(): Attribute
    {
        return Attribute::get(fn ($value): ?bool => $value === null ? $this->terrain?->can_pass : (bool) $value);
    }

    protected function isDevelopable(): Attribute
    {
        return Attribute::get(fn ($value): ?bool => $value === null ? $this->terrain?->is_developable : (bool) $value);
    }

    /** 村として所属できるセルに精霊樹がある。地形でも許可が未設定なら false。 */
    public function hasSpiritTree(): bool
    {
        return $this->is_developable === true;
    }

    public function allowsInitialMembership(): bool
    {
        return $this->hasSpiritTree();
    }

    /**
     * 隣接テーブルのレコード一覧
     */
    public function neighbors(): HasMany
    {
        return $this->hasMany(VillageNeighbor::class, 'hex_id', 'hex_id');
    }

    /**
     * 隣接する Village モデル一覧を直接取得（多対多）
     */
    public function adjacentVillages(): BelongsToMany
    {
        return $this->belongsToMany(
            Village::class,
            'village_neighbors',
            'hex_id',          // 中間テーブルの自分のキー
            'neighbor_hex_id', // 中間テーブルの相手のキー
            'hex_id',          // Village の自分のキー
            'hex_id'           // Village の相手のキー
        );
    }
}

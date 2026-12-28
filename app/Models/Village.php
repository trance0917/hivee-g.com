<?php

namespace App\Models;

use App\Enums\VillageDropSource;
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
 * @property string|null $recruitment_message
 * @property Carbon|null $recruitment_updated_at
 * @property string|null $policy_message
 * @property Carbon|null $policy_updated_at
 * @property string $terrain_code
 * @property int $level
 * @property int $exp
 * @property bool|null $can_pass
 * @property bool|null $is_developable
 * @property bool|null $is_territory_eligible
 * @property int|null $center_village_id
 * @property int|null $mayor_user_id
 * @property Carbon|null $founded_at
 * @property Carbon|null $disbands_at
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

    // 村民限定の方針は、所属確認を済ませた村詳細と編集結果にだけ明示的に含める。
    protected $hidden = ['policy_message', 'policy_updated_at'];

    // ★Laravel 11以降の推奨：casts() メソッド
    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'level' => 'integer',
            'exp' => 'integer',
            // 未開村はNULL、中心は自分のID。マスの主キーと型をそろえて所属を比較する。
            'center_village_id' => 'integer',
            'mayor_user_id' => 'integer',
            'founded_at' => 'datetime',
            'disbands_at' => 'datetime',
            'name_changed_at' => 'datetime',
            'recruitment_updated_at' => 'datetime',
            'policy_updated_at' => 'datetime',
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

    /** 村詳細・入村・移籍の確認で同じ募集文を使う。入村の可否には関係しない。 */
    public function recruitmentDetails(): array
    {
        return [
            'recruitment_message' => $this->recruitment_message,
            'recruitment_updated_at' => $this->recruitment_updated_at?->toISOString(),
        ];
    }

    /** 募集文とは独立して保存・削除できる、現在の村人向けの方針。 */
    public function policyDetails(): array
    {
        return [
            'policy_message' => $this->policy_message,
            'policy_updated_at' => $this->policy_updated_at?->toISOString(),
        ];
    }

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
        // テスト村を初期化してから所属先を選び直すまで、旧駐屯地に残る参照は集計しない。
        return $this->hasMany(Character::class, 'village_id')->whereHas('user', fn ($q) => $q->whereNotNull('users.village_id'))
            ->whereNotNull('specialty')->whereNull('destination_village_id')
            // 討伐中の妖精は出発地に数えない。
            ->whereNull('boss_sortie_id')
            ->where(fn ($q) => $q->whereNull('harvest_expedition_id')->orWhereNotNull('stationed_at'));
    }

    public function specialDropItems(VillageDropSource $source = VillageDropSource::Fairy): BelongsToMany
    {
        return $this->belongsToMany(Item::class, $source->itemsTable());
    }

    /** 地図の目印と詳細一覧で、在庫と村ごとの当選率を同じ条件で判定する。 */
    public function availableSpecialDropItems(VillageDropSource $source = VillageDropSource::Fairy): BelongsToMany
    {
        $stock = $source->itemsTable();

        return $this->specialDropItems($source)
            ->where('remaining_quantity', '>', 0)
            ->whereExists(function ($rates) use ($source, $stock) {
                $rates->selectRaw('1')->from($source->ratesTable().' as rates')
                    ->whereColumn('rates.village_id', $stock.'.village_id')
                    ->whereRaw("CASE {$stock}.rarity WHEN 'normal' THEN rates.normal_rate_bps WHEN 'rare' THEN rates.rare_rate_bps ELSE 0 END > 0");
            });
    }

    // 一方だけに在庫がある村も地図で発見できるよう、GPSの有無を一覧クエリで取得する。
    public function availableGpsDropItems(): BelongsToMany
    {
        return $this->availableSpecialDropItems(VillageDropSource::Gps);
    }

    public function gpsDropItemPreviews(): \Illuminate\Support\Collection
    {
        return $this->specialDropItemPreviews(VillageDropSource::Gps);
    }

    /** 同一の品・レア度は一度だけ表示し、入手方法を区別する。 */
    public function allDropItemPreviews(): \Illuminate\Support\Collection
    {
        $items = $this->specialDropItemPreviews()->concat($this->gpsDropItemPreviews());

        return $items->groupBy(fn ($item) => $item->rarity.':'.$item->code)
            ->map(function ($group) {
                $preview = $group->first();
                if ($group->count() > 1) {
                    $preview->harvest_method = 'both';
                }

                return $preview;
            })->sortBy('rarity')->values();
    }

    /** 入手可能な村独自アイテムを、ノーマル→レア、同じ枠では配置順に返す。 */
    public function specialDropItemPreviews(VillageDropSource $source = VillageDropSource::Fairy): \Illuminate\Support\Collection
    {
        $stock = $source->itemsTable();

        return $this->availableSpecialDropItems($source)->toBase()
            ->join('item_categories', 'item_categories.id', '=', 'items.category_id')
            ->orderBy($stock.'.rarity')
            ->orderBy($stock.'.id')
            ->select(['items.code', 'items.name', 'items.unit_weight', 'item_categories.code as category_code', $stock.'.rarity'])
            ->selectRaw("'village' as source, NULL as specialty, ? as harvest_method", [$source->value])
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
        // 地形変更前の「可」が残っていても、固定地形では開村も駐屯もできない。
        return Attribute::get(fn ($value): ?bool => Terrain::prohibitsSettlement($this->terrain_code)
            ? false : ($value === null ? $this->terrain?->is_developable : (bool) $value));
    }

    /** 周囲6マスへの編入可否。中心の開村可否や通行可否とは独立して上書きする。 */
    protected function isTerritoryEligible(): Attribute
    {
        // 中心にできないだけの川などは従来どおり個別指定を優先する。
        return Attribute::get(fn ($value): ?bool => Terrain::prohibitsSettlement($this->terrain_code)
            ? false : ($value === null ? $this->terrain?->is_territory_eligible : (bool) $value));
    }

    /** 村として所属できるセルに精霊樹がある。地形でも許可が未設定なら false。 */
    public function hasSpiritTree(): bool
    {
        // 開村可能なだけの空き地や、隣の村に編入済みの土地には精霊樹を置かない。
        // 定期処理が遅れても期限ちょうどから旧村への入村・移籍・新規駐屯を止める。
        return $this->center_village_id !== null && $this->center_village_id === $this->id
            && $this->is_developable === true && (! $this->disbands_at || $this->disbands_at->isFuture());
    }

    public function allowsInitialMembership(): bool
    {
        return $this->hasSpiritTree();
    }

    /** 妖精の駐屯はマス単位。空き地・村の周辺でも開発可能なら使える。廃村処理中の中心は除く。 */
    public function allowsStationing(): bool
    {
        return $this->is_developable === true && (! $this->disbands_at || $this->disbands_at->isFuture());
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

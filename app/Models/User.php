<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\Traits\SelectAccessorTrait;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\DatabaseNotificationCollection;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $village_transfer_available_at
 * @property string|null $village_transfer_token
 * @property Carbon|null $village_joined_at
 * @property string $password
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read DatabaseNotificationCollection<int, DatabaseNotification> $notifications
 * @property-read int|null $notifications_count
 * @method static \Database\Factories\UserFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereEmail($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereEmailVerifiedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User wherePassword($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereRememberToken($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereUpdatedAt($value)
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\UserSocialAccount> $user_social_accounts
 * @property-read int|null $user_social_accounts_count
 * @mixin \Eloquent
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SelectAccessorTrait, SoftDeletes;

    protected $guarded = [];

    protected $hidden = [
        'village_journey',
        'password',
        'remember_token',
        'api_token',
        'active_email',
        'email_login_enabled_at',
        // テスト用の区分は管理画面にだけ表示する。
        'is_test_user',
        'notification_preferences',
        // BGM・効果音の選択は本人の初期データと設定保存時だけ返す。
        'audio_preferences',
        // 自己紹介は本人の初期データと村民手帳にだけ明示的に載せる。
        'bio',
    ];

    public const PROFILE_CHANGE_DAYS = ['name' => 14, 'text_id' => 30];

    public function nextProfileChangeAt(string $field): ?Carbon
    {
        return $this->getAttribute($field.'_changed_at')?->copy()->addDays(self::PROFILE_CHANGE_DAYS[$field]);
    }

    public const NOTICE_DEFAULTS = [
        'push_enabled' => true,
        'push_direct' => true,
        'push_return' => true,
        'push_follow' => false,
        'push_village_level' => false,
        'email_enabled' => false,
        'email_notices' => false,
        'email_direct' => false,
        'email_return' => false,
        'email_follow' => false,
        'email_village_level' => false,
    ];

    public function noticePreferences(): array
    {
        return array_replace(self::NOTICE_DEFAULTS, $this->notification_preferences ?? []);
    }

    public function canReceiveWorldMail(): bool
    {
        return $this->email_verified_at !== null && filter_var($this->email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public function acceptsWorldMail(string $key): bool
    {
        $prefs = $this->noticePreferences();

        return $prefs['email_enabled'] && $prefs[$key] && $this->canReceiveWorldMail();
    }

    protected function casts(): array
    {
        return [
            'village_id' => 'integer',
            'is_test_user' => 'boolean',
            'village_naming_pending' => 'boolean',
            'village_joined_at' => 'datetime',
            'village_transfer_available_at' => 'datetime',
            'village_journey' => 'array',
            'email_verified_at' => 'datetime',
            'email_login_enabled_at' => 'datetime',
            'name_changed_at' => 'datetime',
            'text_id_changed_at' => 'datetime',
            'notification_preferences' => 'array',
            'audio_preferences' => 'array',
            'password' => 'hashed',
        ];
    }

    public static function boot() {
        parent::boot();

        static::creating(function ($user) {
            // SNS登録ではNULLを明示し、本人が次の画面で公開IDを確定する。
            if (array_key_exists('text_id', $user->getAttributes())) return;

            do {
                $text_id = Str::random(2) . '-' . Str::random(4) . '-' . Str::random(4);
            } while (self::withTrashed()->matchingTextId($text_id)->exists());
            $user->text_id = $text_id;
        });
    }

    /** 呼び出し側が本人と入村先の行を排他ロックし、所属変更と一緒に保存する。 */
    public function enterVillage(Village $village, Carbon $at): void
    {
        $this->village_naming_pending = !$village->has_had_residents && $village->name === null;
        // 初代は開村者。猶予中の再入村では命名権を復活させず、村長を決めて廃村を取り消す。
        $village->mayor_user_id ??= $this->id;
        if ($village->disbands_at) {
            $village->disbands_at = null;
        }
        if (!$village->has_had_residents || $village->isDirty(['mayor_user_id', 'disbands_at'])) {
            $village->has_had_residents = true;
            $village->save();
        }
        if ($this->village_id === null) {
            // テスト村初期化後の再選択では既存の妖精と未選択枠も新しい中心へ戻す。通常の移籍では到着時に駐屯地を更新する。
            Character::where('user_id', $this->id)->whereNull('specialty')->update(['village_id' => $village->id]);
            $this->characters()->update(['village_id' => $village->id, 'stationed_at' => $at]);
        }
        $this->village()->associate($village);
        $this->village_joined_at = $at;
    }

    // 所属は出発時に変更済み。到着後に一括更新やポーリングは必要ない。
    public function activeJourney(): ?array
    {
        $journey = $this->village_journey;
        return $journey && $this->village_id && $journey['end'] > now()->timestamp ? $journey : null;
    }

    public function requiresProfileSetup(): bool
    {
        // 新規SNSアカウントは空の表示名とNULLの公開IDで作る。既存プロフィールは引き継ぐ。
        return $this->name === '' && $this->text_id === null;
    }

    protected function profileSetupRequired(): Attribute
    {
        return Attribute::get(fn (): bool => $this->requiresProfileSetup());
    }

    public function scopeMatchingTextId(Builder $query, string $textId): Builder
    {
        // MySQL/MariaDBはtext_idの照合順序が大文字小文字を区別しないため、既存の索引を使う。
        if (in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $query->where('text_id', $textId);
        }

        return $query->whereRaw('LOWER(text_id) = ?', [strtolower($textId)]);
    }

    // ユーザーの所属村。妖精の滞在村とは別の概念。
    public function village(): BelongsTo
    {
        return $this->belongsTo(Village::class);
    }

    /** 既存の禁止期間が重なっている場合は無期限、次に最も遅い期限を優先する。 */
    public function activeChatBan(): HasOne
    {
        return $this->hasOne(ChatBan::class)->active()
            ->orderByRaw('CASE WHEN expires_at IS NULL THEN 0 ELSE 1 END')
            ->orderByDesc('expires_at');
    }

    /** 妖精はユーザーが保有する複数の採集要員。 */
    public function characters(): HasMany
    {
        // 移動や収穫を指示できるのは、お迎えが完了した妖精だけ。
        return $this->hasMany(Character::class)->whereNotNull('specialty');
    }

    /** 倉庫にある品目と個数。妖精の装備枠に移した品は含まない。 */
    public function inventoryItems(): BelongsToMany
    {
        return $this->belongsToMany(Item::class, 'user_items')
            ->using(UserItem::class)->withPivot('quantity');
    }

    /** 倉庫の上限に加算する、確定済みの増枠履歴。 */
    /** 倉庫にある装備現物。装着中・携行中を除く。 */
    public function storedEquipment(): HasMany
    {
        return $this->hasMany(EquipmentInstance::class)->whereNull('equipment_id')->whereNull('carrier_id');
    }

    public function inventoryExpansions(): HasMany
    {
        return $this->hasMany(UserInventoryExpansion::class);
    }

    public function user_social_accounts()
    {
        return $this->hasMany(UserSocialAccount::class);
    }

    public function getAvatarUrlAttribute():string //avatar_url
    {
        if ($this->avatar) {
            return asset(  '/storage/users/' . $this->id . '/' . $this->avatar);
        }
        return asset('/assets/images/icon-gender.svg');
    }
}

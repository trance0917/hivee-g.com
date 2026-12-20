<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use App\Events\WorldNotificationCreated;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Class Notification
 *
 * @property int $id
 * @property int $user_id
 * @property int $notification_type
 * @property string|null $related_type
 * @property int|null $related_id
 * @property string|null $value
 * @property bool $is_read
 * @property Carbon $notified_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property User $user
 * @package App\Models
 * @property-read mixed $formatted_message
 * @property-read Model|\Eloquent|null $related
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Notification newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Notification newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Notification query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Notification whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Notification whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Notification whereIsRead($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Notification whereNotificationType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Notification whereNotifiedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Notification whereRelatedId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Notification whereRelatedType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Notification whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Notification whereUserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Notification whereValue($value)
 * @property \Illuminate\Support\Carbon|null $read_at 既読日時（nullなら未読）
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Notification whereReadAt($value)
 * @mixin \Eloquent
 */
class Notification extends Model
{
	protected $table = 'notifications';

	protected $casts = [
        'return_details' => 'array',
		'user_id' => 'int',
		'notification_type' => 'int',
		'related_id' => 'int',
		'read_at' => 'datetime:y-m-d H:i:s',
		'notified_at' => 'datetime:y-m-d H:i:s',
	];

	protected $fillable = [
		'user_id',
		'notification_type',
		'related_type',
		'related_id',
		'value',
		'read_at',
		'notified_at'
	];


    public const NOTIFICATION_TYPE_WELCOME = 100;

    public const TYPE_FOLLOW = 200;
    public const TYPE_HARVEST_RETURN = 300;
    public const TYPE_VILLAGE_NAME = 400;
    public const TYPE_ANNOUNCEMENT = 500;
    public const TYPE_VILLAGE_LEVEL = 600;

    public const TYPE_BOSS = 700;

    // 長い素材名でも通知本文の255文字を越えないよう、品目の境界で分ける。
    public static function recordBoss(User $user, BossEvent $event, array $names): void
    {
        $title = $event->rules['name'].($event->hp ? '・時間切れ' : '・討伐成功');
        $message = $title;
        foreach ($names ?: ['獲得品なし'] as $name) {
            if (mb_strlen($message.$name) > 245) {
                self::publish($user, self::TYPE_BOSS, $event, $message);
                $message = $title;
            }
            $message .= '　'.$name;
        }
        self::publish($user, self::TYPE_BOSS, $event, $message);
    }

    public static function recordAnnouncement(User $recipient, string $message): self
    {
        return self::publish($recipient, self::TYPE_ANNOUNCEMENT, null, $message);
    }

    public static function recordVillageLevel(Village $village): void
    {
        $message = ($village->display_name ?? '所属村').'の精霊樹がLv '.$village->level.'になりました。';
        foreach ($village->residents()->sharedLock()->lazyById(250) as $resident) {
            self::publish($resident, self::TYPE_VILLAGE_LEVEL, $village, $message);
        }
    }

    public function mailPreferenceKey(): ?string
    {
        return match ($this->notification_type) {
            self::TYPE_ANNOUNCEMENT => 'email_notices',
            self::TYPE_FOLLOW => 'email_follow',
            self::TYPE_HARVEST_RETURN => 'email_return',
            self::TYPE_VILLAGE_LEVEL => 'email_village_level',
            default => null,
        };
    }

    /** 決定時の村名と変更者名を保存し、その後の改名でも当時のお知らせを読めるようにする。 */
    public static function recordVillageName(Village $village, User $editor, ?string $previousName): void
    {
        $message = $previousName === null
            ? "{$editor->name}さんが村の名前を「{$village->name}」に決めました。"
            : "{$editor->name}さんが村名を「{$previousName}」から「{$village->name}」に変更しました。";
        foreach ($village->residents()->select('id')->sharedLock()->lazyById(250) as $resident) {
            self::publish($resident->id, self::TYPE_VILLAGE_NAME, $village, $message);
        }
    }

    public static function recordFollow(User $recipient, User $sender): void
    {
        self::publish($recipient, self::TYPE_FOLLOW, $sender, $sender->name);
    }

    public static function recordHarvestReturn(HarvestExpedition $trip, HarvestExpeditionMember $member, User $owner, Character $fairy, ?array $bag): void
    {
        if ($owner->trashed()) {
            return;
        }
        $details = ['member_id' => $member->id];
        if ($bag !== null && $bag['full']) {
            $details['weight'] = $bag['weight'];
            $details['capacity'] = $bag['capacity'];
        }
        self::publish($owner, self::TYPE_HARVEST_RETURN, $trip, $fairy->name, $member->settled_at, $details);
    }

    private static function publish(int|User $recipient, int $type, ?Model $subject, string $name, ?\DateTimeInterface $when = null, ?array $returnDetails = null): self
    {
        $owner = $recipient instanceof User ? $recipient->id : $recipient;
        $notice = new self(['user_id' => $owner, 'notification_type' => $type,
            'related_type' => $subject?->getMorphClass(), 'related_id' => $subject?->getKey(),
            'value' => $name, 'notified_at' => $when ?? now()]);
        if ($returnDetails !== null) {
            $notice->return_details = $returnDetails;
        }
        $key = $notice->mailPreferenceKey();
        if ($key && $recipient instanceof User && $recipient->acceptsWorldMail($key)) {
            // 遅延して帰着を処理した場合も、プレイヤーに通知されてから10分待つ。
            $notice->mail_due_at = $type === self::TYPE_HARVEST_RETURN ? now()->addMinutes(10) : now();
        }
        $notice->save();
        event(new WorldNotificationCreated($owner, $notice->worldPayload()));
        return $notice;
    }

    public function worldPayload(): array
    {
        return [
            'id' => $this->id, 'message' => $this->formatted_message,
            'kind' => match ($this->notification_type) {
                self::TYPE_FOLLOW => 'follow',
                self::TYPE_VILLAGE_LEVEL => 'village_level',
                self::TYPE_HARVEST_RETURN => 'return',
                default => null,
            },
            'notified_at' => $this->notified_at->toIso8601String(), 'read_at' => $this->read_at?->toIso8601String(),
            'target' => match ($this->notification_type) {
                self::TYPE_FOLLOW => ['kind' => 'user', 'id' => $this->related_id],
                self::TYPE_HARVEST_RETURN => ['kind' => 'result', 'id' => $this->related_id],
                default => null,
            },
        ];
    }

    /** 送信時点にベル・手帳のどちらかで確認済みなら帰着メールは送らない。 */
    public function needsMail(): bool
    {
        if ($this->notification_type !== self::TYPE_HARVEST_RETURN) {
            return true;
        }
        if ($this->read_at !== null || !isset($this->return_details['member_id'])) {
            return false;
        }
        $member = HarvestExpeditionMember::whereKey($this->return_details['member_id'])
            ->where('user_id', $this->user_id)->sharedLock()->first(['result_read_at']);
        return $member !== null && $member->result_read_at === null;
    }

    private function harvestReturnMessage(): string
    {
        $message = $this->value.'が駐屯地に帰着しました。';
        $details = $this->return_details;
        if (isset($details['weight'], $details['capacity'])) {
            return $message.'バッグがいっぱいです（'.number_format($details['weight']).' / '.number_format($details['capacity']).'）。次の収穫に出るには、所属村に戻して荷下ろししてください。';
        }
        return $message.'収穫結果を確認できます。';
    }

    protected $appends = ['formatted_message'];

	public function user()
	{
		return $this->belongsTo(User::class);
	}

    public function related(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'related_type', 'related_id');
    }

    public function getFormattedMessageAttribute() //formatted_message
    {
        if ($this->notification_type === self::NOTIFICATION_TYPE_WELCOME) {
            return 'Hiveeへようこそ！';
        }

        return match ($this->notification_type) {
            self::TYPE_VILLAGE_NAME, self::TYPE_ANNOUNCEMENT, self::TYPE_VILLAGE_LEVEL, self::TYPE_BOSS => $this->value,
            self::TYPE_FOLLOW => $this->value.'さんにフォローされました。',
            self::TYPE_HARVEST_RETURN => $this->harvestReturnMessage(),
            default => '新しい通知が届きました。',
        };
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class ChatBan extends Model
{
    protected $fillable = [
        'user_id',
        'moderator_user_id',
        'reason',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function moderator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moderator_user_id');
    }

    public function remainingLabel(): string
    {
        if ($this->expires_at === null) {
            return '無期限';
        }

        // 期限直前でも「残り0分」と表示しないよう、表示する単位で端数を切り上げる。
        $seconds = max(1, $this->expires_at->getTimestamp() - now()->getTimestamp());
        [$unit, $label] = match (true) {
            $seconds >= 86400 => [86400, '日'],
            $seconds >= 3600 => [3600, '時間'],
            default => [60, '分'],
        };

        return '残り'.(int) ceil($seconds / $unit).$label;
    }

    public static function ensureCanSend(User $user): void
    {
        $ban = $user->activeChatBan()->first();
        if ($ban !== null) {
            throw ValidationException::withMessages([
                'message' => '現在あなたはチャットが禁止されています（'.$ban->remainingLabel().'）。',
            ]);
        }
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query->whereNull('expires_at')
                ->orWhere('expires_at', '>', now());
        });
    }
}

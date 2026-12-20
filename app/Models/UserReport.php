<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class UserReport extends Model
{
    // 受付時の許可リストと管理画面の表示名を揃える。対応状況は管理画面だけで変更する。
    public const REASONS = [
        'abuse' => '暴言・誹謗中傷',
        'spam' => '迷惑行為・連続投稿',
        'profile' => '不適切な名前・画像・自己紹介',
        'solicitation' => '出会い目的・勧誘',
        'cheating' => '不正行為',
        'other' => 'その他',
    ];

    protected $fillable = ['reporter_id', 'reported_user_id', 'source', 'message_id', 'evidence', 'reason', 'details'];

    protected function casts(): array
    {
        return ['evidence' => 'array', 'reviewed_at' => 'datetime'];
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    public function reportedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_user_id');
    }
}

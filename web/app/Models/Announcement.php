<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class Announcement extends Model
{
    public const CATEGORIES = [
        'news' => 'お知らせ', 'event' => 'イベント', 'update' => 'アップデート', 'maintenance' => 'メンテナンス',
    ];

    protected $fillable = ['category', 'title', 'body', 'published_at'];

    protected function casts(): array
    {
        return ['published_at' => 'immutable_datetime'];
    }

    // 取り下げは日時を空にして下書きへ戻す。予約時刻と同時に公開する。
    public function status(): string
    {
        if (! $this->published_at) {
            return '下書き';
        }

        return $this->published_at->isFuture() ? '公開予約' : '公開中';
    }
}

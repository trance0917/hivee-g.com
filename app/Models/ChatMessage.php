<?php

namespace App\Models;

use App\Enums\ChatMessageType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ChatMessage extends Model
{
    use SoftDeletes;

    // IP/UAおよび公開IDのスナップショットはクライアント値で上書きさせず、送信APIでサーバー側から設定する。
    protected $fillable = [
        'user_id',
        'sender_user_text_id',
        'type',
        'target_id',
        'recipient_user_id',
        'recipient_user_text_id',
        'message',
    ];

    // 管理用の接続情報を通常のAPIレスポンスに含めない。
    protected $hidden = [
        // 旧形式の送信元セルも含め、現在地は発言の一部として公開しない。
        'origin_h3',
        'ip_address',
        'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'type' => ChatMessageType::class,
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    /** 履歴・送信結果・リアルタイム配信で共通の公開項目。IP/UA等の管理情報は含めない。 */
    public function toChatPayload(): array
    {
        return [
            'id' => $this->id,
            'type' => (int) $this->getRawOriginal('type'),
            // 個人チャンネルへ送信済みの旧村の発言を、移籍後の画面で識別する。
            // 交流広場は所属村とは別の宛先を持ち得るため、必ず発言自身に中心IDを付ける。
            ...(in_array($this->type, [ChatMessageType::VillageMember, ChatMessageType::Plaza], true)
                ? ['village_id' => (int) $this->target_id] : []),
            'user_id' => $this->user_id,
            // 村全体に表示したまま、相手本人の画面でだけメンションを強調できるようにする。
            ...($this->type === ChatMessageType::VillageMember && $this->mention_user_id
                ? ['mention' => ['id' => (int) $this->mention_user_id, 'name' => $this->mention_name]] : []),
            'sender_user_name' => $this->user?->name,
            // 全体チャットは未ログインでも購読できるため、画像URLは参加者限定の配信だけに添える。
            'sender_avatar_url' => $this->type === ChatMessageType::Global ? null : $this->user?->avatar_url,
            // 履歴から返信できるよう現在の公開IDを返し、関連を取得できない旧行では保存時の控えを使う。
            'sender_user_text_id' => $this->user?->text_id ?? $this->sender_user_text_id,
            'recipient_user_id' => $this->recipient_user_id,
            'recipient_user_name' => $this->recipient?->name,
            // 自分から送った個人チャットでは、返信対象の相手をサムネイルにも使う。
            'recipient_avatar_url' => $this->type === ChatMessageType::Direct ? $this->recipient?->avatar_url : null,
            'recipient_user_text_id' => $this->recipient?->text_id ?? $this->recipient_user_text_id,
            'message' => $this->message,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}

<?php

namespace App\Http\Requests\Api;

use App\Enums\ChatMessageType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreChatMessageRequest extends FormRequest
{
    // 本文に含まれる記号ではなく、選択された送り先だけで配信範囲を決める。
    private const TYPES = [
        'village' => ChatMessageType::VillageMember,
        'global' => ChatMessageType::Global,
        'direct' => ChatMessageType::Direct,
        'normal' => ChatMessageType::Normal,
    ];

    public function rules(): array
    {
        return [
            'type' => ['bail', 'required', 'string', Rule::in(array_keys(self::TYPES))],
            'message' => ['bail', 'required', 'string', 'max:100'],
            'recipient_text_id' => ['bail', 'required_if:type,direct', 'prohibited_unless:type,direct', 'string', 'regex:/\A[A-Za-z0-9_-]{3,255}\z/'],
            // 発信元は直近の測位登録から取得し、送信リクエストでの指定を認めない。
            'origin_h3' => ['prohibited'],
            'location_id' => ['bail', 'required_if:type,normal', 'prohibited_unless:type,normal', 'uuid'],
            // 送信前に確認した相手。公開IDが変更・再利用されても別人に届けない。
            'recipient_user_id' => ['required_if:type,direct', 'prohibited_unless:type,direct', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'origin_h3.*' => '現在地を確認できませんでした。',
            'location_id.*' => '通常チャットの位置情報を確認してください。',
            'type.*' => '送り先を選んでください。',
            'message.*' => '本文は1〜100文字で入力してください。',
            'recipient_text_id.*' => '個人チャットの宛先を確認してください。',
            'recipient_user_id.*' => '個人チャットの宛先を確認してください。',
        ];
    }

    public function chatType(): ChatMessageType
    {
        return self::TYPES[$this->validated('type')];
    }
}

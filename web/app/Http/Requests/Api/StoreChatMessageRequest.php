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
        'plaza' => ChatMessageType::Plaza,
        'global' => ChatMessageType::Global,
        'direct' => ChatMessageType::Direct,
        'normal' => ChatMessageType::Normal,
    ];

    public function rules(): array
    {
        return [
            'type' => ['bail', 'required', 'string', Rule::in(array_keys(self::TYPES))],
            'message' => ['bail', 'required', 'string', 'max:100'],
            // 交流は広場の選択、村民限定は画面に表示した村と現在の所属の一致確認に使う。
            'village_id' => ['bail', 'required_if:type,plaza,village', 'prohibited_unless:type,plaza,village', 'integer', 'min:1'],
            'mention_user_id' => ['bail', 'prohibited_unless:type,village', 'integer', 'min:1'],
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
            'village_id.*' => '送信先の村を確認してください。画面を更新してからもう一度お試しください。',
            'mention_user_id.*' => '村のメンション先を確認してください。',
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

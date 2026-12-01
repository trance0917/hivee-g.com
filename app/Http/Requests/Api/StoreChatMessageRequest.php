<?php

namespace App\Http\Requests\Api;

use App\Enums\ChatMessageType;
use App\Models\ChatBan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreChatMessageRequest extends FormRequest
{
    // 本文に含まれる記号ではなく、選択された送り先だけで配信範囲を決める。
    private const TYPES = [
        'village' => ChatMessageType::VillageMember,
        'global' => ChatMessageType::Global,
        'direct' => ChatMessageType::Direct,
        'shout_3' => ChatMessageType::Nearby3,
        'shout_6' => ChatMessageType::Nearby6,
    ];

    public function rules(): array
    {
        return [
            'type' => ['bail', 'required', 'string', Rule::in(array_keys(self::TYPES))],
            'message' => ['bail', 'required', 'string', 'max:100'],
            'recipient_text_id' => ['bail', 'required_if:type,direct', 'prohibited_unless:type,direct', 'string', 'regex:/\A[A-Za-z0-9_-]{3,255}\z/'],
            'origin_h3' => ['bail', 'required_if:type,shout_3,shout_6', 'prohibited_unless:type,shout_3,shout_6', 'string', 'regex:/\A[0-9a-f]{15}\z/'],
            // 送信前に確認した相手。公開IDが変更・再利用されても別人に届けない。
            'recipient_user_id' => ['required_if:type,direct', 'prohibited_unless:type,direct', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'origin_h3.*' => '現在地を確認できませんでした。',
            'type.*' => '送り先を選んでください。',
            'message.*' => '本文は1〜100文字で入力してください。',
            'recipient_text_id.*' => '個人チャットの宛先を確認してください。',
            'recipient_user_id.*' => '個人チャットの宛先を確認してください。',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isEmpty() && ChatBan::query()->where('user_id', $this->user()->id)->active()->exists()) {
                $validator->errors()->add('message', '現在チャットを送信できません。');
            }
        }];
    }

    public function chatType(): ChatMessageType
    {
        return self::TYPES[$this->validated('type')];
    }
}

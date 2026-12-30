<?php

namespace App\Rules;

/** プロフィールと妖精作成で共通の表示名ルール。 */
final class DisplayName
{
    public static function rules(): array
    {
        // Unicodeの文字・十進数字を許可する。半角・全角の混在も含めて数字だけの名前は拒否する。
        return ['bail', 'required', 'string', 'max:16', 'regex:/\A[\p{L}\p{Nd}]+\z/u', 'not_regex:/\A\p{Nd}+\z/u'];
    }

    public static function messages(): array
    {
        return [
            'name.required' => '名前を入力してください。',
            'name.max' => '名前は16文字以内で入力してください。',
            'name.regex' => '名前に記号・絵文字・空白は使用できません。',
            'name.not_regex' => '数字だけの名前は使えません。',
        ];
    }
}

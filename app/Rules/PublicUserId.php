<?php

namespace App\Rules;

use App\Models\User;

/** 初回設定・プロフィール編集・管理画面で、公開IDの文字種と予約済みIDの扱いを揃える。 */
final class PublicUserId
{
    public const RULES = ['bail', 'required', 'string', 'regex:/\A[A-Za-z0-9_-]{3,16}\z/'];
    public const MESSAGES = [
        'text_id.required' => '公開IDを入力してください。',
        'text_id.regex' => '公開IDは半角英数字・ハイフン・アンダースコアで3〜16文字にしてください。',
    ];
    public const TAKEN = 'この公開IDはすでに使われています。';

    public static function exists(string $textId, ?int $except = null): bool
    {
        // ソフトデリート済みのIDもDBのユニーク制約に含まれる。
        return User::withTrashed()->matchingTextId($textId)
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))->exists();
    }
}

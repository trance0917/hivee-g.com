<!doctype html><html lang="ja"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>メールの確認 | Hivee</title>
<main><h1>メールアドレスの確認</h1><p>SNSに登録したアドレスへ確認コードを送りました。10分以内に入力してください。</p>
<form action="/login/verify-email" method="post">@csrf
<label>確認コード <input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required autofocus></label>
<button>確認してログイン</button></form>@error('code')<p role="alert">{{ $message }}</p>@enderror
{{-- 確認コードの入力状態は別タブで文書を読んでも維持する。 --}}
<p><a href="{{ route('legal.terms', [], false) }}" target="_blank" rel="noopener noreferrer">利用規約</a> ・
<a href="{{ route('legal.privacy', [], false) }}" target="_blank" rel="noopener noreferrer">プライバシーポリシー</a></p>
<a href="/">トップへ戻る</a></main></html>

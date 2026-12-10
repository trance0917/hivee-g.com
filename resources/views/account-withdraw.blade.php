<!doctype html><html lang="ja"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>退会の確認 | Hivee</title>
<main><h1>退会の確認</h1><p>{{ auth()->user()->name }}さんのアカウントを終了します。同じSNSで登録し直すと、新しいアカウントが作成されます。</p>
<form method="post">@csrf<input type="hidden" name="account" value="{{ auth()->id() }}">
<label><input type="checkbox" name="confirm" value="1" required>コイン・購入履歴・妖精・個人チャットを引き継げないことを確認しました。</label>
<button type="submit">退会する</button></form><p><a href="/world">ワールドに戻る</a></p></main></html>

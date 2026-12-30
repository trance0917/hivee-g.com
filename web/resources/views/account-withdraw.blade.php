<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>退会の確認 | Hivee</title>
    <style>
        body { margin: 0; color: #43352b; background: #f5f1e8; line-height: 1.75; }
        main { margin: 5vh auto; max-width: 32rem; padding: 1.5rem; background: #fffdf6; border: 1px solid #d5bf94; overflow-wrap: anywhere; }
        h1 { font-size: 1.35rem; margin: 0; }
        fieldset { min-width: 0; margin: 1.5rem 0; padding: 1rem; border: 1px solid #d5bf94; }
        fieldset p { margin: .5rem 0 0; font-size: .93rem; }
        select, button { font: inherit; padding: .5rem; border-radius: .2rem; }
        select { width: 100%; border: 1px solid #aa9068; }
        button { margin-top: 1rem; padding-inline: 1rem; border: 0; color: white; background: #893b34; cursor: pointer; }
        a { color: #235445; }
        [role="alert"] { color: #952f20; }
    </style>
</head>
<body>
<main>
    <h1>退会の確認</h1>
    <p>{{ auth()->user()->name }}さんのアカウントを終了します。同じSNSで登録し直すと、新しいアカウントが作成されます。</p>
    @if ($errors->any())
        <p role="alert">{{ $errors->first() }}</p>
    @endif
    <form method="post">
        @csrf
        <input type="hidden" name="account" value="{{ auth()->id() }}">
        {{-- 退会は通常のフォーム送信。村長にだけ移籍時と同じ後任候補を表示し、確認チェックは再表示時もやり直す。 --}}
        @if ($succession['is_mayor'])
            <fieldset>
                <legend>今の村の次の村長</legend>
                @if (count($succession['candidates']))
                    {{-- 公開IDは表示用。退会時の指名は変更されない村人のIDで確定する。 --}}
                    <select name="successor_id" aria-label="次の村長">
                        <option value="">自動で選ぶ</option>
                        @foreach ($succession['candidates'] as $person)
                            <option value="{{ $person['id'] }}" @selected(old('successor_id') === (string) $person['id'])>
                                {{ $person['name'] ?: '名前未設定' }}{{ $person['text_id'] !== '' ? '（@'.$person['text_id'].'）' : '' }}・{{ rtrim(rtrim(number_format($person['contribution'], 2), '0'), '.') }} pt
                            </option>
                        @endforeach
                    </select>
                    <p>自動の場合は、退会時に精霊樹への熟練度貢献が最も高い村人が引き継ぎます。同点なら在籍の長い順です。</p>
                @else
                    <p>退会後、村人が0人のまま7日経つと廃村になり、村名・村旗・精霊樹・村チャットなどが消えます。期限までに誰かが入村すると村は存続します。</p>
                @endif
            </fieldset>
        @endif
        <label><input type="checkbox" name="confirm" value="1" required>コイン・購入履歴・妖精・個人チャットを引き継げないことを確認しました。</label>
        <div><button type="submit">退会する</button></div>
    </form>
    <p><a href="/world">ワールドに戻る</a></p>
</main>
</body>
</html>

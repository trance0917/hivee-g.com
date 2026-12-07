<!doctype html>
<html lang="ja">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<body style="margin:0;padding:24px 12px;background:#f6f2e8;color:#392f27;font-family:sans-serif">
<main style="max-width:540px;margin:auto;padding:24px;background:#fffdf8;border:1px solid #dfcda9;border-radius:8px">
    <p style="color:#83632f;font-weight:bold">Hivee</p>
    <h1 style="font-size:20px">{{ $heading }}</h1>
    <p style="line-height:1.7;white-space:pre-line">{{ $body }}</p>
    <p><a href="{{ rtrim(config('app.url'), '/') }}/world" style="color:#79571e">ワールドを開く</a></p>
    <p style="margin-top:24px;font-size:13px;color:#665e54">配信設定はワールドの歯車 → 通知設定から変更できます。</p>
</main>
</body>
</html>

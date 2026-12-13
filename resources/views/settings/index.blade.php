<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>設定 | Hivee</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-slate-50 text-slate-900">
    <main class="mx-auto max-w-xl px-6 py-12">
        <h1 class="mb-6 text-2xl font-bold">Hivee 設定</h1>
        {{-- 入村可否も既存の村エディターで編集する。 --}}
        <a class="block rounded-md border border-slate-200 bg-white px-5 py-4 font-semibold hover:bg-slate-100"
           href="{{ route('settings.villages') }}">村の入村設定・登録・削除</a>
        <a class="mt-3 block rounded-md border border-slate-200 bg-white px-5 py-4 font-semibold hover:bg-slate-100"
           href="{{ route('settings.spirit-tree-sizes') }}">精霊樹のサイズ比較</a>
        <a class="mt-3 block rounded-md border border-slate-200 bg-white px-5 py-4 font-semibold hover:bg-slate-100"
           href="{{ route('settings.chat-control.index') }}">チャット禁止の管理</a>
        <a class="mt-3 block rounded-md border border-slate-200 bg-white px-5 py-4 font-semibold hover:bg-slate-100"
           href="{{ route('settings.items.index') }}">アイテムマスタ管理</a>
        <a class="mt-3 block rounded-md border border-slate-200 bg-white px-5 py-4 font-semibold hover:bg-slate-100"
           href="{{ route('settings.bundles.index') }}">ショップのセット商品</a>
        <a class="mt-3 block rounded-md border border-slate-200 bg-white px-5 py-4 font-semibold hover:bg-slate-100"
           href="{{ route('settings.gachas.index') }}">有料ガチャ管理</a>
        <a class="mt-3 block rounded-md border border-slate-200 bg-white px-5 py-4 font-semibold hover:bg-slate-100"
           href="{{ route('settings.login-bonuses.index') }}">連続ログインボーナス</a>
        <a class="mt-3 block rounded-md border border-slate-200 bg-white px-5 py-4 font-semibold hover:bg-slate-100"
           href="{{ route('settings.terrain-harvest.index') }}">地形別の収穫時間</a>
    </main>
</body>
</html>

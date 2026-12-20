<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- 入村設定と従来の登録・削除で同じ地図を使う。 --}}
    {{-- 中心拠点と周囲6マスは別々に設定する。 --}}
    <title>村の開村設定・登録・削除 | Hivee</title>
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/settings/villages.tsx'])
</head>
<body>
    <div id="village-map-editor" data-prefectures="{{ $prefectures->toJson() }}"
         data-terrains="{{ $terrains->toJson() }}"></div>
</body>
</html>

<!DOCTYPE html>
<html lang="ja">
<head>
    @if(app()->environment('production'))
        <script async src="https://www.googletagmanager.com/gtm.js?id=GTM-NRKHKHKQ"></script>
        <script>
            window.dataLayer = window.dataLayer || [];
            function gtag(){dataLayer.push(arguments);}
            gtag('js', new Date());
        </script>
    @endif
    <meta charset="UTF-8">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Hivee（ハイビー）｜妖精と村を育てる地図ゲーム</title>
    {{-- 初期データの取得中にトップの表示幅に合う背景だけを先読みする。 --}}
    @if(request()->is('/'))
        <link rel="preload" as="image" href="/assets/images/index/valley-mobile.webp" media="(orientation: portrait)">
        <link rel="preload" as="image" href="/assets/images/index/valley.webp" media="(orientation: landscape)">
    @endif
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/main.tsx'])
</head>
<body>
@if(session('login_error'))<p role="alert">{{ session('login_error') }}</p>@endif
<div id="app" data-model-stages="{{ json_encode($modelStages) }}"></div>
@if ($managed = session(\App\Services\ManagedLogin::KEY))
    @include('settings.users.session')
@endif
@include('settings.users.session-sync')
</body>
</html>

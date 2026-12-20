{{-- 規約の本文・ページ間の移動は、JavaScriptやゲームの初期データに依存させない。 --}}
@php
    $pages = [
        'terms' => '利用規約',
        'privacy' => 'プライバシーポリシー',
        'tokushoho' => '特定商取引法に基づく表記',
    ];
@endphp
<!doctype html>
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
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {{-- 事業者の氏名を含む公開文書は、直接閲覧できる状態で検索結果から除外する。 --}}
    <meta name="robots" content="noindex">
    <title>{{ $pages[$page] }} | Hivee（ハイビー）</title>
    <link rel="stylesheet" href="/assets/css/legal.css">
</head>
<body id="top">
    <header>
        <a class="brand" href="/"><img src="/assets/images/index/hivee.webp" alt="Hivee トップページ"></a>
        <a href="/">ホームへ</a>
    </header>
    <nav aria-label="利用条件と個人情報">
        @foreach ($pages as $key => $label)
            <a href="{{ route('legal.'.$key, [], false) }}" @if ($page === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
    <main>
        <h1>{{ $pages[$page] }}</h1>
        @yield('content')
    </main>
    <footer>
        <a href="/">ホームへ</a>
        <small>© Hivee</small>
        <a href="#top">先頭へ ↑</a>
    </footer>
</body>
</html>

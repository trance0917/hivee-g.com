<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>遊び方ガイド | Hivee（ハイビー）</title>
    {{-- ゲーム画面とは独立させ、別タブで開いても音や報酬のダイアログを起動しない。 --}}
    @viteReactRefresh
    @vite('resources/js/pages/PlayGuide.tsx')
</head>
<body>
    <header class="guide-bar">
        <a href="/"><img src="/assets/images/index/hivee.webp" width="1280" height="418" alt="Hivee トップへ"></a>
        <nav aria-label="ゲームへの入口">
            <a href="/faq">よくある質問</a>
            @auth
                <a href="/world">ワールドへ</a>
            @else
                <a href="/">トップへ</a>
            @endauth
        </nav>
    </header>
    <main>
        <div class="guide-cover">
            <h1>遊び方ガイド</h1>
            <p>妖精と素材を集めて、<br>みんなで村の精霊樹を育てよう。</p>
        </div>
        <div id="play-guide">
            <noscript>解説を読むには、JavaScriptを有効にしてください。<a href="/faq">よくある質問へ</a></noscript>
        </div>
    </main>
</body>
</html>

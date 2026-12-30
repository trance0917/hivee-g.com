<!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>{{ $title }} | Hivee</title>
{{-- ログインできない場合にも、ゲームや地図を読み込まず利用できる入口。 --}}
<style>
*{box-sizing:border-box}body{margin:0;padding:clamp(12px,4vw,56px) 12px;color:#403728;background:radial-gradient(ellipse at top,#fffbee,#e1ebe1);min-height:100dvh;font:16px/1.75 system-ui,sans-serif}main{margin:auto;max-width:40rem;padding:clamp(16px,5vw,38px);background:#fffdf6;border:1px solid #d6bd87;border-radius:18px;box-shadow:0 12px 32px #33564015}h1,h2,header{font-family:serif;color:#285443}h1{font-size:1.5rem}h2{font-size:1.18rem}header,nav{display:flex;gap:8px 18px;flex-wrap:wrap;font-size:.92rem}header{padding-bottom:14px;border-bottom:1px solid #ded5bf}a{color:#365747;text-underline-offset:4px}label{display:block;margin:12px 0}input,button,textarea,select{width:100%;min-height:46px;border:1px solid #cfbd90;border-radius:7px;background:white;color:inherit;padding:8px;font:inherit}button{background:#295648;color:white;cursor:pointer;font-weight:bold}details,nav{margin-top:1em;border-top:1px solid #e5d9bd;padding-top:12px}summary{cursor:pointer;font-weight:bold}small{display:block;color:#675b48}p{overflow-wrap:anywhere}[role=alert]{color:#a23925}
</style></head><body><main>
{{-- ログイン前の問い合わせやFAQからも操作説明を参照できる。 --}}
<header><a href="/">Hivee ホーム</a><a href="/guide">遊び方ガイド</a><a href="/faq">よくある質問</a><a href="/contact">お問い合わせ</a></header>
<h1>{{ $title }}</h1>
@if(isset($errors) && $errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
@yield('content')
<nav><a href="/terms">利用規約</a><a href="/privacy">プライバシーポリシー</a><a href="/tokushoho">特定商取引法に基づく表記</a></nav>
</main></body></html>

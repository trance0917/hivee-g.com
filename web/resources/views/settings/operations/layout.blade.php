<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>{{ $title }} | Hivee 設定</title>
{{-- 小さい画面では検索と複数の操作を折り返し、横スクロールは取引表の内側だけに限定する。 --}}
@vite('resources/css/app.css')
@stack('assets')
<style>
body{background:#f1f5f7;color:#213949;font:16px/1.6 system-ui,sans-serif}main{max-width:1180px;margin:auto;padding:20px clamp(10px,3vw,36px) 64px}
h1{font-size:1.6rem;font-weight:700;margin:18px 0}h2{font-size:1.1rem;font-weight:650;margin:6px 0}
.ops a{color:#165f79;text-decoration:underline;text-underline-offset:4px}.ops section,.ops article{border-radius:12px;background:white;border:1px solid #d5e0e5;padding:clamp(12px,2vw,22px);margin:14px 0;overflow-wrap:anywhere}
.ops .row{display:flex;flex-wrap:wrap;align-items:center;gap:10px 16px}.ops .cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,210px),1fr));gap:12px}
/* 地図の操作ボタンや管理者用の主ボタンに標準の背景色を上書きしない。 */
.ops .cards strong{display:block;font-size:1.4rem}.ops label{display:block;max-width:100%;margin:6px 0}.ops :where(input,select,button):not(:where(.maplibregl-ctrl *)){max-width:100%;padding:8px 12px;min-height:42px;background:white;border:1px solid #bccdd6;border-radius:6px}
.ops button[type=submit],.ops .primary{background:#24566a;color:white;cursor:pointer}.ops .wide{width:100%;display:block}.ops input[type=checkbox]{vertical-align:middle}
.ops .scroll{overflow-x:auto}.ops table{width:100%;text-align:left}.ops td,.ops th{padding:10px;border-bottom:1px solid #e2e8ef;vertical-align:top}.ops th{background:#eff4f6;white-space:nowrap}
.ops small{display:block;color:#586d77;font-size:.85rem}.ops [role=status]{padding:10px 14px;background:#d8f2e9}.ops [role=alert]{color:#a43828}.ops [aria-current=page]{font-weight:700;color:#143b4e}
</style></head><body><main class="ops">
<nav class="row"><a href="{{ route('settings.index') }}">‹ 設定</a>
@foreach(['operations'=>'運営','purchases'=>'購入履歴','ledger'=>'取引履歴','sales'=>'売上','support'=>'お問い合わせ','gifts'=>'プレゼント管理','treasures'=>'宝箱','forge'=>'工房'] as $route=>$text)
<a href="{{ route('settings.'.$route) }}" @if(request()->routeIs('settings.'.$route)) aria-current="page" @endif>{{ $text }}</a>
@endforeach</nav>
<h1>{{ $title }}</h1>
@if(session('message'))<p role="status">{{ session('message') }}</p>@endif
@if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
@yield('content')
</main></body></html>

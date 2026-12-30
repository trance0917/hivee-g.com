<!doctype html>
<html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>セット商品 | Hivee 設定</title>@vite('resources/css/app.css')</head>
<body class="bg-slate-50 text-slate-900"><main class="mx-auto max-w-4xl space-y-4 p-5">
    <a class="underline" href="{{ route('settings.index') }}">設定に戻る</a>
    <h1 class="text-2xl font-bold">ショップのセット商品</h1>
    @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
    <a class="inline-block rounded bg-slate-800 px-4 py-2 text-white" href="{{ route('settings.bundles.create') }}">セットを追加</a>
    @foreach($bundles as $bundle)
        <a class="block rounded border bg-white p-3 hover:bg-slate-100" href="{{ route('settings.bundles.edit', $bundle) }}">
            <strong>{{ $bundle->name }}</strong>　{{ number_format($bundle->price) }} コイン
            <small class="block">{{ $bundle->is_active ? '販売設定オン' : '販売停止' }}　{{ $bundle->starts_on ?? '開始日指定なし' }} ～ {{ $bundle->ends_on ?? '期限なし' }}　{{ $bundle->purchase_limit ? '1人'.$bundle->purchase_limit.'回まで' : '回数制限なし' }}</small>
        </a>
    @endforeach
    {{ $bundles->links() }}
</main></body></html>

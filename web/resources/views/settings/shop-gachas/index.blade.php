<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>有料ガチャ管理 | Hivee</title>@vite('resources/css/app.css')</head>
<body class="bg-slate-50"><main class="mx-auto max-w-3xl p-5">
<a class="underline" href="{{ route('settings.index') }}">設定に戻る</a>
<div class="my-4 flex items-center justify-between"><h1 class="text-2xl font-bold">有料ガチャ管理</h1>
<a class="rounded border bg-white px-3 py-2" href="{{ route('settings.gachas.create') }}">ガチャ枠を追加</a></div>
@if(session('status'))<p role="status" class="mb-2 text-green-800">{{ session('status') }}</p>@endif
<table class="w-full bg-white text-left text-sm"><thead><tr><th>順番</th><th>ガチャ名</th><th>1回の価格</th><th>公開設定</th></tr></thead><tbody>
@foreach($gachas as $gacha)
    <tr class="border-t"><td>{{ $gacha->position }}</td><td class="py-3"><a class="underline" href="{{ route('settings.gachas.edit', $gacha) }}">{{ $gacha->name }}</a></td>
    <td>{{ $gacha->price === null ? '未設定' : number_format($gacha->price).' コイン' }}</td><td>{{ $gacha->is_active ? '公開' : '下書き' }}</td></tr>
@endforeach
</tbody></table>{{ $gachas->links() }}
</main></body></html>

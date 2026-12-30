<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>地形別の収穫時間 | Hivee</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-slate-50 text-slate-900">
<main class="mx-auto max-w-2xl px-4 py-8">
    <a href="{{ route('settings.index') }}" class="text-sm text-slate-600 underline">設定に戻る</a>
    <h1 class="mt-5 text-2xl font-bold">地形別の収穫時間</h1>
    <p class="my-4 text-sm text-slate-600">収穫先に到着してから帰路につくまでの時間です。0秒で即時帰路となり、変更は新しく予約する遠征から適用されます。</p>
    @if (session('status'))<p role="status" class="mb-3 rounded bg-green-50 p-3 text-green-800">{{ session('status') }}</p>@endif
    @if ($errors->any())<p role="alert" class="mb-3 rounded bg-red-50 p-3 text-red-800">{{ $errors->first() }}</p>@endif
    <table class="w-full rounded border border-slate-200 bg-white text-left text-sm">
        <thead class="bg-slate-100"><tr><th scope="col" class="p-3">地形</th><th scope="col" class="p-3">滞在時間（秒）</th></tr></thead>
        <tbody>
        @foreach ($terrains as $terrain)
            <tr class="border-t border-slate-200">
                <th scope="row" class="p-3">{{ $terrain->name }}<span class="block text-xs font-normal text-slate-500">{{ $terrain->code }}</span></th>
                <td class="p-3">
                    <form method="post" action="{{ route('settings.terrain-harvest.update', $terrain) }}" class="flex items-center gap-2">
                        @csrf @method('PUT')
                        <input type="hidden" name="expected_seconds" value="{{ $terrain->harvest_seconds }}">
                        <input type="number" name="seconds" value="{{ $terrain->harvest_seconds }}" min="0" max="65535" step="1" required
                               aria-label="{{ $terrain->name }}の滞在秒数" class="w-24 rounded border border-slate-300 px-2 py-1 text-right">
                        <button class="rounded border border-slate-300 px-3 py-1" aria-label="{{ $terrain->name }}の滞在時間を更新">更新</button>
                    </form>
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
</main>
</body>
</html>

<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>通報の管理 | Hivee</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-slate-50 text-slate-900">
<main class="mx-auto max-w-5xl px-4 py-8">
    <a href="{{ route('settings.index') }}" class="text-sm text-slate-600 underline">設定に戻る</a>
    <h1 class="my-5 text-2xl font-bold">通報の管理</h1>

    {{-- 対応状況を切り替えたときは先頭ページに戻し、詳細への移動では位置を保つ。 --}}
    <nav aria-label="対応状況で絞り込み" class="mb-4 flex flex-wrap gap-2 text-sm">
        @foreach ($statuses + ['all' => 'すべて'] as $key => $label)
            <a href="{{ route('settings.reports.index', ['filter' => $key]) }}"
               @if ($filter === $key) aria-current="page" @endif
               @class(['rounded border px-3 py-2', 'border-slate-800 bg-slate-800 text-white' => $filter === $key,
                        'border-slate-300 bg-white hover:bg-slate-100' => $filter !== $key])>{{ $label }}</a>
        @endforeach
    </nav>

    <ul class="divide-y divide-slate-200 rounded border border-slate-200 bg-white">
        @forelse ($reports as $report)
            <li>
                <a href="{{ route('settings.reports.show', ['report' => $report, 'filter' => $filter, 'page' => $reports->currentPage()]) }}"
                   class="grid grid-cols-2 items-start gap-3 p-4 text-sm hover:bg-slate-50 md:grid-cols-[10rem_1.5fr_1fr_1fr_auto]">
                    <div>
                        <span class="text-slate-500">#{{ $report->id }}</span>
                        <span @class(['ml-1 font-semibold', 'text-amber-800' => $report->status === 'pending',
                                     'text-green-800' => $report->status === 'resolved',
                                     'text-slate-600' => $report->status === 'dismissed'])>{{ $statuses[$report->status] }}</span>
                        <span class="block text-slate-600">{{ $report->created_at?->format('Y/m/d H:i') }}</span>
                    </div>
                    <div>
                        <span class="block font-semibold">{{ $reasons[$report->reason] ?? $report->reason }}</span>
                        <span class="text-slate-600">{{ $sources[$report->source] ?? $report->source }}</span>
                    </div>
                    <div>
                        <span class="text-xs text-slate-500">対象ユーザー</span>
                        @include('settings.reports.user', ['user' => $report->reportedUser])
                    </div>
                    <div>
                        <span class="text-xs text-slate-500">通報者</span>
                        @include('settings.reports.user', ['user' => $report->reporter])
                    </div>
                    <span class="self-center text-sky-800 underline">詳細を確認</span>
                </a>
            </li>
        @empty
            <li class="p-5 text-sm text-slate-600">該当する通報はありません。</li>
        @endforelse
    </ul>

    @if ($reports->total())
        <nav aria-label="通報一覧のページ" class="mt-4 flex flex-wrap gap-4 text-sm">
            <span>全{{ $reports->total() }}件・{{ $reports->currentPage() }} / {{ $reports->lastPage() }}ページ</span>
            @if ($reports->previousPageUrl())
                <a href="{{ $reports->previousPageUrl() }}" rel="prev" class="underline">前の25件</a>
            @endif
            @if ($reports->nextPageUrl())
                <a href="{{ $reports->nextPageUrl() }}" rel="next" class="underline">次の25件</a>
            @endif
        </nav>
    @endif
</main>
</body>
</html>

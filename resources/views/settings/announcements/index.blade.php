<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>トップのお知らせ | Hivee 設定</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-[#f8f8f4] text-slate-900">
<main class="mx-auto max-w-4xl px-4 py-8">
    <a class="text-sm text-emerald-900 underline" href="{{ route('settings.index') }}">‹ 設定に戻る</a>
    <header class="my-6 flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-bold text-[#173f36]">トップのお知らせ</h1>
        <a class="rounded-lg bg-[#205547] px-5 py-3 text-white" href="{{ route('settings.announcements.create') }}">＋ 新規投稿</a>
    </header>
    <p class="mb-4 text-sm leading-6 text-slate-600">公開した記事は<a class="underline" href="{{ route('index') }}#news">トップページ</a>で誰でも読めます。日時は日本時間、一覧は更新順です。</p>
    @if(session('message'))
        <p role="status" class="mb-4 rounded-lg bg-emerald-100 p-3 text-emerald-950">{{ session('message') }}</p>
    @endif
    {{-- 下書きは未公開のまま編集でき、予約記事は公開日時で見分けられる。 --}}
    <ul class="mb-5 divide-y divide-stone-200 rounded-xl border border-stone-200 bg-white">
        @forelse($posts as $post)
            <li class="flex items-center justify-between gap-3 p-4 sm:px-6">
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-slate-600">
                        @php($status = $post->status())
                        <span @class(['rounded px-2 py-1 text-xs font-bold', 'bg-emerald-100 text-emerald-900'=>$status==='公開中', 'bg-sky-100 text-sky-900'=>$status==='公開予約', 'bg-stone-100'=>$status==='下書き'])>{{ $status }}</span>
                        {{ $categories[$post->category] }}
                        <span>{{ $post->published_at?->format('Y/m/d H:i') }}</span>
                    </div>
                    <h2 class="mt-2 font-bold wrap-anywhere">{{ $post->title }}</h2>
                </div>
                <a aria-label="{{ $post->title }}を編集" class="shrink-0 rounded-lg border border-emerald-800/40 px-4 py-2.5 text-sm text-emerald-900" href="{{ route('settings.announcements.edit', $post) }}">編集</a>
            </li>
        @empty
            <li class="p-10 text-center text-slate-600">まだ投稿はありません。</li>
        @endforelse
    </ul>
    {{ $posts->links() }}
</main>
</body>
</html>

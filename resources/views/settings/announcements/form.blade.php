<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>お知らせの{{ $post->exists ? '編集' : '新規投稿' }} | Hivee 設定</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-[#f8f8f4] text-slate-900">
<main class="mx-auto max-w-3xl px-4 py-8">
    <a class="text-sm text-emerald-900 underline" href="{{ route('settings.announcements.index') }}">‹ お知らせ一覧に戻る</a>
    <h1 class="my-6 text-2xl font-bold text-[#173f36]">お知らせの{{ $post->exists ? '編集' : '新規投稿' }}</h1>
    <form method="post" action="{{ $post->exists ? route('settings.announcements.update', $post) : route('settings.announcements.store') }}"
          class="grid gap-5 rounded-xl border border-stone-200 bg-white p-4 sm:p-7">
        @csrf
        @if($post->exists) @method('PUT') @endif
        @if($errors->any())
            <ul role="alert" class="rounded bg-red-50 p-3 text-sm text-red-900">
                @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
            </ul>
        @endif
        <div class="grid gap-4 sm:grid-cols-2">
            <label class="grid gap-2">種類
                <select class="rounded-lg border border-stone-300 bg-white p-3" name="category" required>
                    @foreach($categories as $value => $label)
                        <option value="{{ $value }}" @selected(old('category', $post->category)===$value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="grid min-w-0 gap-2">公開日時（日本時間）
                <input class="w-full min-w-0 rounded-lg border border-stone-300 p-3" type="datetime-local" name="published_at" value="{{ old('published_at', $post->published_at?->format('Y-m-d\TH:i')) }}">
            </label>
        </div>
        <label class="grid gap-2">タイトル（100文字以内）
            <input class="w-full rounded-lg border border-stone-300 p-3" required maxlength="100" name="title" value="{{ old('title', $post->title) }}">
        </label>
        <label class="grid gap-2">本文（5,000文字以内）
            <textarea class="w-full rounded-lg border border-stone-300 p-3 leading-7" required maxlength="5000" name="body" rows="10">{{ old('body', $post->body) }}</textarea>
        </label>
        {{-- タイトル欄のEnterで意図せず公開中の記事を取り下げないよう、明示的なボタン操作に限る。 --}}
        <button type="submit" disabled hidden>保存方法を選択</button>
        <p class="text-sm leading-6 text-slate-600">本文は改行を保って表示します。公開日時が空欄ならすぐに公開し、未来の日時なら公開を予約します。下書きに戻すと公開・予約を取り消します。</p>
        <div class="flex flex-wrap justify-between gap-3 border-t border-stone-200 pt-5">
            <button class="rounded-lg border border-emerald-800/40 px-4 py-3 text-sm text-emerald-900" type="submit" name="action" value="draft">{{ $post->published_at ? '下書きに戻す' : '下書き保存' }}</button>
            <button class="rounded-lg bg-[#205547] px-4 py-3 text-sm text-white" type="submit" name="action" value="publish">{{ $post->published_at ? '公開内容を更新' : '公開・予約する' }}</button>
        </div>
    </form>
</main>
</body>
</html>

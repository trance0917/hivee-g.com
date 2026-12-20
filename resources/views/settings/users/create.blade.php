<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>テストユーザーを作成 | Hivee 設定</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-slate-50 text-slate-900">
<main class="mx-auto max-w-xl px-4 py-8 sm:px-6 sm:py-12">
    <a class="text-sm text-sky-900 underline underline-offset-4" href="{{ route('settings.users.index') }}">‹ ユーザー一覧に戻る</a>
    <h1 class="mt-5 text-2xl font-bold">テストユーザーを作成</h1>
    <p class="mt-3 text-sm leading-relaxed text-slate-600">作成後は一覧からログインできます。初回は妖精と所属村の選択から始まります。</p>
    {{-- 通常のユーザーと同じプロフィール規則を使い、メールやSNSの連携は行わない。 --}}
    <form class="mt-6 space-y-6 rounded-lg border border-slate-200 bg-white p-5 sm:p-7" method="post" action="{{ route('settings.users.store') }}">
        @csrf
        <div>
            <label for="name" class="font-semibold">ユーザー名</label>
            <input id="name" name="name" required maxlength="16" value="{{ old('name') }}" placeholder="例　テスト花子" autocomplete="off"
                   class="mt-2 block min-h-12 w-full rounded-md border border-slate-300 px-3" aria-describedby="name-guide">
            <p id="name-guide" class="mt-1.5 text-sm text-slate-600">16文字以内。数字だけの名前、記号、空白は使えません。</p>
            @error('name')<p role="alert" class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="text_id" class="font-semibold">公開ID</label>
            <div class="mt-2 flex items-center rounded-md border border-slate-300 pl-3 focus-within:ring-2 focus-within:ring-sky-800">
                <span aria-hidden="true" class="text-slate-500">@</span>
                <input id="text_id" name="text_id" required minlength="3" maxlength="16" value="{{ old('text_id', $suggestion) }}" autocomplete="off" autocapitalize="none" spellcheck="false"
                       class="min-h-12 min-w-0 grow px-2 outline-none" aria-describedby="id-guide">
            </div>
            <p id="id-guide" class="mt-1.5 text-sm text-slate-600">候補は変更できます。半角英数字・ハイフン・アンダースコアで3〜16文字。英字は小文字で登録します。</p>
            @error('text_id')<p role="alert" class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div class="flex flex-wrap items-center justify-end gap-5 border-t border-slate-200 pt-5">
            <a href="{{ route('settings.users.index') }}" class="text-sm text-slate-600 underline underline-offset-4">キャンセル</a>
            <button class="min-h-11 rounded-md bg-[#204a6d] px-6 font-semibold text-white hover:bg-sky-950">作成する</button>
        </div>
    </form>
</main>
</body>
</html>

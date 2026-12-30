<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ユーザー一覧 | Hivee 設定</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-slate-50 text-slate-900">
<main class="mx-auto max-w-6xl px-4 py-7 sm:px-8 sm:py-10">
    <a class="text-sm text-sky-900 underline underline-offset-4" href="{{ route('settings.index') }}">‹ 設定に戻る</a>
    <div class="mt-5 flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-bold">ユーザー一覧 <span class="ml-1 text-base font-normal text-slate-600">{{ number_format($users->total()) }}人</span></h1>
        <a class="inline-flex min-h-11 items-center rounded-md bg-[#204a6d] px-4 font-semibold text-white hover:bg-sky-950"
           href="{{ route('settings.users.create') }}">＋ テストユーザーを作成</a>
    </div>
    <p class="mt-3 text-sm leading-relaxed text-slate-600">
        「ログイン」でこのブラウザのゲームユーザーが切り替わります。操作は本人のデータに反映されます。代理ログインは最長{{ \App\Services\ManagedLogin::MINUTES }}分です。
    </p>
    @if (session('created_user_id'))
        <p class="mt-4 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-emerald-900" role="status">テストユーザー（ID {{ session('created_user_id') }}）を作成しました。</p>
    @endif
    @if ($managed = session(\App\Services\ManagedLogin::KEY))
        @include('settings.users.session')
    @endif
    <form method="get" action="{{ route('settings.users.index') }}" class="mt-6 flex flex-wrap items-end gap-3 rounded-lg border border-slate-200 bg-white p-4">
        <label class="min-w-0 basis-full text-sm font-semibold sm:flex-1">ユーザーを検索
            <input name="q" value="{{ $search }}" type="search" maxlength="100" placeholder="ユーザー名・公開ID・内部ID"
                   class="mt-1.5 block min-h-11 w-full rounded-md border border-slate-300 px-3 text-base font-normal">
        </label>
        <label class="grow text-sm font-semibold sm:grow-0">区分
            <select name="kind" class="mt-1.5 block min-h-11 w-full rounded-md border border-slate-300 bg-white px-3 text-base font-normal sm:min-w-36">
                <option value="">すべて</option>
                <option value="test" @selected($kind === 'test')>テスト</option>
                <option value="regular" @selected($kind === 'regular')>一般</option>
            </select>
        </label>
        <button class="min-h-11 rounded-md border border-sky-900 px-5 font-semibold text-sky-900 hover:bg-sky-50">検索</button>
        <a href="{{ route('settings.users.index') }}" class="inline-flex min-h-11 items-center text-sm text-slate-600 underline underline-offset-4">クリア</a>
        @if ($errors->any()) <p role="alert" class="basis-full text-red-700">{{ $errors->first() }}</p> @endif
    </form>
    {{-- スマホでも対象とログインボタンは同じ行に置き、村・妖精・登録日をその下にまとめる。 --}}
    <div class="mt-5 overflow-hidden rounded-lg border border-slate-200 bg-white">
        <div class="hidden grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_6rem_7rem_6rem] gap-4 bg-slate-100 px-5 py-3 text-sm font-semibold text-slate-600 md:grid" aria-hidden="true">
            <span>ユーザー</span><span>所属村</span><span>妖精</span><span>登録日</span><span class="text-center">操作</span>
        </div>
        <ul>
        @forelse ($users as $user)
            <li @class(['grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-2 border-slate-200 px-4 py-4 md:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_6rem_7rem_6rem] md:gap-4 md:border-t md:px-5',
                'border-t' => !$loop->first, 'bg-emerald-50' => session('created_user_id') === $user->id])>
                <div class="flex min-w-0 items-center gap-3">
                    <img alt="" loading="lazy" src="{{ $user->avatar_url }}" class="size-11 shrink-0 rounded-full border border-slate-200 bg-slate-50 object-cover">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            {{-- 詳細の確認に代理ログインは必要ない。 --}}
                            <a class="break-all font-bold underline" href="{{ route('settings.player',$user->id) }}">{{ $user->name ?: '名前未設定' }}</a>
                            @if ($user->is_test_user)<span class="rounded border border-teal-200 bg-teal-50 px-1.5 py-0.5 text-xs text-teal-800">テスト</span>@endif
                        </div>
                        <p class="mt-0.5 break-all text-sm text-slate-600">{{ $user->text_id ? '@'.$user->text_id : '公開ID未設定' }} <span class="ml-1 whitespace-nowrap text-xs">ID {{ $user->id }}</span></p>
                    </div>
                </div>
                <div class="col-span-2 flex flex-wrap gap-x-4 gap-y-1 text-sm text-slate-600 md:contents">
                    <span class="break-all"><span class="md:sr-only">所属村 </span>{{ $user->village?->display_name ?? '未所属' }}</span>
                    <span><span class="md:sr-only">妖精 </span>{{ $user->characters_count }}体</span>
                    <span><span class="md:sr-only">登録日 </span>{{ $user->created_at?->format('Y/m/d') ?? '—' }}</span>
                </div>
                <form class="col-start-2 row-start-1 md:col-start-5" method="post" action="{{ route('settings.users.login', $user) }}">
                    @csrf
                    @if (data_get($managed, 'user_id') === $user->id)
                        <a href="/world" class="inline-flex min-h-11 w-full items-center justify-center text-sm text-teal-800 underline">ログイン中</a>
                    @else
                        <button class="min-h-11 w-full rounded-md border border-slate-300 px-3 text-sm font-semibold text-sky-900 hover:border-sky-700 hover:bg-sky-50"
                                aria-label="{{ $user->name }}（ID {{ $user->id }}）でログイン">ログイン</button>
                    @endif
                </form>
            </li>
        @empty
            <li class="px-5 py-12 text-center text-slate-600">該当するユーザーはいません。</li>
        @endforelse
        </ul>
    </div>
    <div class="mt-5">{{ $users->links() }}</div>
</main>
@include('settings.users.session-sync')
</body>
</html>

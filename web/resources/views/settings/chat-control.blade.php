<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>チャット禁止の管理 | Hivee</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-slate-50 text-slate-900">
<main class="mx-auto max-w-5xl px-4 py-8">
    <a href="{{ route('settings.index') }}" class="text-sm text-slate-600 underline">設定に戻る</a>
    <h1 class="my-5 text-2xl font-bold">チャット禁止の管理</h1>

    <form method="get" action="{{ route('settings.chat-control.index') }}" class="mb-5 flex flex-wrap items-end gap-2">
        <label class="grid gap-1 text-sm font-semibold">ユーザー名・公開IDで検索
            <input type="search" name="q" value="{{ $search }}" maxlength="255" placeholder="名前または公開IDの一部"
                   class="rounded border border-slate-300 bg-white px-3 py-2 font-normal">
        </label>
        <button class="rounded border border-slate-300 bg-white px-4 py-2 text-sm">検索</button>
        {{-- 通報の対象者を単独で確認していることを明示し、通常検索にも戻れるようにする。 --}}
        @if ($userId !== null)
            <span class="py-2 text-sm">対象ユーザー #{{ $userId }} のみ表示</span>
        @endif
        @if ($search !== '' || $userId !== null)
            <a href="{{ route('settings.chat-control.index') }}" class="px-2 py-2 text-sm underline">絞り込みを解除</a>
        @endif
    </form>
    @if (session('status'))
        <p role="status" class="mb-3 rounded bg-green-50 p-3 text-green-800">{{ session('status') }}</p>
    @endif
    @if ($errors->any())
        <p role="alert" class="mb-3 rounded bg-red-50 p-3 text-red-800">{{ $errors->first() }}</p>
    @endif

    <div class="overflow-x-auto rounded border border-slate-200 bg-white">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-100 text-slate-700">
                <tr>
                    <th scope="col" class="p-3">ユーザー</th>
                    <th scope="col" class="p-3">現在の状態</th>
                    <th scope="col" class="p-3">禁止設定</th>
                </tr>
            </thead>
            <tbody>
            @forelse ($users as $user)
                @php($params = ['user' => $user, 'q' => $search, 'page' => $users->currentPage(), 'user_id' => $userId])
                <tr class="border-t border-slate-200">
                    <th scope="row" class="p-3">
                        {{ $user->name ?: '名前未設定' }}
                        <span class="block font-normal text-slate-600">{{ $user->text_id ? '@'.$user->text_id : 'ID未設定' }}</span>
                    </th>
                    <td class="p-3">
                        @if ($ban = $user->activeChatBan)
                            <strong class="text-red-800">禁止中（{{ $ban->remainingLabel() }}）</strong>
                            @if ($ban->expires_at)
                                <span class="block whitespace-nowrap text-slate-600">{{ $ban->expires_at->format('Y/m/d H:i:s') }} まで</span>
                            @endif
                        @else
                            送信可
                        @endif
                    </td>
                    <td class="p-3">
                        <div class="flex flex-wrap items-center gap-2">
                            <form method="post" action="{{ route('settings.chat-control.update', $params) }}" class="flex items-center gap-1">
                                @csrf
                                @method('PUT')
                                <select name="unit" aria-label="{{ $user->name }} の期間の単位" class="rounded border border-slate-300 px-2 py-1">
                                    <option value="minutes">分</option>
                                    <option value="hours">時間</option>
                                    <option value="days">日</option>
                                </select>
                                <input type="number" name="duration" min="1" step="1" required placeholder="期間"
                                       aria-label="{{ $user->name }} の禁止期間" class="w-20 rounded border border-slate-300 px-2 py-1">
                                <input type="text" name="reason" maxlength="500" value="{{ $ban?->reason }}" placeholder="禁止の理由（任意）"
                                       aria-label="{{ $user->name }} の禁止理由" class="rounded border border-slate-300 px-2 py-1">
                                <button class="whitespace-nowrap rounded bg-slate-800 px-3 py-1 text-white">{{ $ban ? '期間を変更' : '禁止する' }}</button>
                            </form>
                            @if ($ban)
                                <form method="post" action="{{ route('settings.chat-control.destroy', $params) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button class="whitespace-nowrap rounded border border-slate-300 px-3 py-1">解除</button>
                                </form>
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="3" class="p-4">該当するユーザーはいません。</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if ($users->total())
        <nav aria-label="ユーザー一覧のページ" class="mt-4 flex flex-wrap items-center gap-4 text-sm">
            <span>全{{ $users->total() }}件・{{ $users->currentPage() }} / {{ $users->lastPage() }}ページ</span>
            @if ($users->previousPageUrl())
                <a href="{{ $users->previousPageUrl() }}" rel="prev" class="underline">前の50件</a>
            @endif
            @if ($users->nextPageUrl())
                <a href="{{ $users->nextPageUrl() }}" rel="next" class="underline">次の50件</a>
            @endif
        </nav>
    @endif
</main>
</body>
</html>

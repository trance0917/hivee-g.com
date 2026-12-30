{{-- 設定画面とゲーム内で同じ終了操作を提供し、操作中の対象を常に確認できるようにする。 --}}
<form action="{{ route('settings.users.leave') }}" method="post"
      @class(['flex max-w-[calc(100vw-1rem)] items-center gap-2 rounded-lg border border-amber-400 bg-amber-50 px-3 text-xs text-amber-950 shadow-md sm:text-sm',
        'fixed top-[calc(4.25rem+env(safe-area-inset-top))] left-1/2 z-[10000] w-max -translate-x-1/2' => !request()->routeIs('settings.*'),
        'mt-4 w-fit' => request()->routeIs('settings.*')])>
    @csrf
    <span class="shrink-0 font-bold">代理ログイン中</span>
    <span class="min-w-0 truncate">{{ auth()->user()->name ?: '名前未設定' }}（ID {{ $managed['user_id'] }}）</span>
    <button class="min-h-10 shrink-0 font-semibold underline underline-offset-4">終了して一覧へ</button>
</form>

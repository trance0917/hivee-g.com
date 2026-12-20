<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>通報 #{{ $report->id }} | Hivee</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-slate-50 text-slate-900">
<main class="mx-auto max-w-3xl px-4 py-8">
    <a href="{{ route('settings.reports.index', $context) }}" class="text-sm text-slate-600 underline">通報一覧に戻る</a>
    <header class="my-5 flex flex-wrap items-center gap-3">
        <h1 class="text-2xl font-bold">通報 #{{ $report->id }}</h1>
        <span class="rounded bg-slate-200 px-2 py-1 text-sm font-semibold">{{ $statuses[$report->status] }}</span>
        <span class="text-sm text-slate-600">{{ $report->created_at?->format('Y/m/d H:i:s') }} 受付</span>
    </header>

    @if (session('status'))
        <p role="status" class="mb-4 rounded bg-green-50 p-3 text-green-800">{{ session('status') }}</p>
    @endif
    @if ($errors->any())
        <p role="alert" class="mb-4 rounded bg-red-50 p-3 text-red-800">{{ $errors->first() }}</p>
    @endif

    <section class="rounded border border-slate-200 bg-white p-5">
        <div class="grid gap-4 border-b border-slate-200 pb-4 sm:grid-cols-2">
            <div>
                <h2 class="mb-1 text-sm text-slate-600">対象ユーザー</h2>
                @include('settings.reports.user', ['user' => $report->reportedUser])
                @if ($report->reportedUser)
                    {{-- 画像は通報時点の控えと混同しないよう、現在の情報と明記する。 --}}
                    @if ($report->source === 'profile' || $report->reason === 'profile')
                        <figure class="mt-2">
                            <figcaption class="mb-1 text-xs text-slate-600">現在のプロフィール画像</figcaption>
                            @if ($report->reportedUser->avatar)
                                <img src="{{ $report->reportedUser->avatar_url }}" alt="対象ユーザーのプロフィール画像"
                                     width="128" height="128" class="rounded border border-slate-200">
                            @else
                                <span class="text-sm text-slate-600">未設定</span>
                            @endif
                        </figure>
                        {{-- 通報後に編集・削除できるため、現在の公開内容であることを明記する。 --}}
                        <h3 class="mt-2 text-xs text-slate-600">現在の自己紹介</h3>
                        <p class="mt-1 text-sm whitespace-pre-wrap [overflow-wrap:anywhere]">{{ $report->reportedUser->bio ?? '未設定' }}</p>
                    @endif
                    <a href="{{ route('settings.chat-control.index', ['user_id' => $report->reported_user_id]) }}"
                       target="_blank" rel="noopener" class="mt-2 inline-block text-sm text-sky-800 underline">チャット禁止の管理を開く（別タブ）</a>
                @endif
            </div>
            <div>
                <h2 class="mb-1 text-sm text-slate-600">通報者</h2>
                @include('settings.reports.user', ['user' => $report->reporter])
            </div>
        </div>
        <p class="mt-4 text-sm text-slate-600">通報対象　{{ $sources[$report->source] ?? $report->source }}</p>
        <h2 class="mt-1 text-lg font-bold">{{ $reasons[$report->reason] ?? $report->reason }}</h2>
        <h3 class="mt-4 text-sm text-slate-600">通報者の説明</h3>
        <p class="mt-1 break-words whitespace-pre-wrap">{{ $report->details ?? '記入なし' }}</p>

        {{-- 通報時点でサーバーが保存した発言のみを表示し、前後の会話は取り出さない。 --}}
        @if ($evidence = $report->evidence)
            <div class="mt-4 rounded border border-slate-200 bg-slate-50 p-4">
                <h3 class="font-semibold">通報された発言</h3>
                <div class="mt-1 flex flex-wrap gap-x-3 text-sm text-slate-600">
                    <span>{{ $evidence['channel'] }}</span>
                    <span>発言 #{{ $report->message_id }}</span>
                    @if (isset($evidence['event_id']))
                        <span>討伐 #{{ $evidence['event_id'] }}</span>
                    @endif
                    @if (isset($evidence['sent_at']))
                        <time datetime="{{ $evidence['sent_at'] }}">{{ \Illuminate\Support\Carbon::parse($evidence['sent_at'])->timezone(config('app.timezone'))->format('Y/m/d H:i:s') }}</time>
                    @endif
                </div>
                <blockquote class="mt-3 break-words whitespace-pre-wrap">{{ $evidence['body'] }}</blockquote>
            </div>
        @endif
    </section>

    <form method="post" action="{{ route('settings.reports.update', ['report' => $report] + $context) }}"
          class="mt-5 grid gap-4 rounded border border-slate-200 bg-white p-5">
        @csrf
        @method('PUT')
        <input type="hidden" name="version" value="{{ $version }}">
        {{-- 入力エラー後の下書きを、別の通報や更新済みの内容に混ぜない。 --}}
        @php($restore = old('version') === $version)
        <fieldset>
            <legend class="mb-2 font-semibold">対応状況</legend>
            <div class="flex flex-wrap gap-x-6 gap-y-2">
                @foreach ($statuses as $key => $label)
                    <label class="flex cursor-pointer items-center gap-2 py-1">
                        <input type="radio" name="status" value="{{ $key }}" required
                               @checked(($restore ? old('status', $report->status) : $report->status) === $key)>
                        {{ $label }}
                    </label>
                @endforeach
            </div>
            @if ($report->reviewed_at)
                <p class="mt-1 text-sm text-slate-600">対応日時　{{ $report->reviewed_at->format('Y/m/d H:i:s') }}</p>
            @endif
        </fieldset>
        <label class="grid gap-2 text-sm">
            <span class="font-semibold">管理メモ（任意・2,000文字まで）</span>
            @php($note = $restore ? old('admin_note', $report->admin_note) : $report->admin_note)
            <textarea name="admin_note" rows="4" maxlength="2000"
                      class="w-full rounded border border-slate-300 p-3 text-base">{{ is_string($note) ? $note : '' }}</textarea>
        </label>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-slate-600">保存してもチャットは禁止されません。</p>
            <button class="rounded bg-slate-800 px-5 py-2 text-sm font-semibold text-white">対応内容を保存</button>
        </div>
    </form>
</main>
</body>
</html>

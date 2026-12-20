<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>精霊樹の成長条件 | Hivee 設定</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-slate-50 text-slate-900">
@php
    // 全欄0の保存済み設定も、プレイヤーから見ればEXPだけで到達できる。
    $configured = $settings->filter(fn ($row) => array_sum(array_map('array_sum', $row)) > 0);
    $current = $settings->get($level);
    // バリデーション後に戻るまでに条件が更新された場合は、前のフォームを新しい版に混ぜない。
    $restore = old('version') === $version;
@endphp
<main class="mx-auto max-w-5xl px-4 py-8">
    <a href="{{ route('settings.index') }}" class="text-sm text-slate-600 underline">設定に戻る</a>
    <h1 class="mt-5 text-2xl font-bold">精霊樹の成長条件</h1>
    <p class="my-3 text-sm leading-6 text-slate-600">5レベルごとに、必要EXPに加えて村全体で奉納する品の個数を設定できます。全村共通です。</p>
    @if(session('status'))<p role="status" class="my-3 rounded bg-green-50 p-3 text-green-800">{{ session('status') }}</p>@endif
    @if($errors->any())<p role="alert" class="my-3 rounded bg-red-50 p-3 text-red-800">{{ $errors->first() }}</p>@endif
    <div class="grid items-start gap-5 lg:grid-cols-[20rem_1fr]">
        <nav class="rounded-md border border-slate-200 bg-white p-3 sm:p-5" aria-label="到達レベル">
            <h2 class="font-semibold">到達レベルを選択</h2>
            <p class="mt-2 text-xs text-slate-600"><span class="text-emerald-700">◆</span> 奉納条件あり　無印はEXPのみ</p>
            <div class="mt-3 grid grid-cols-4 gap-1.5 sm:grid-cols-5 lg:grid-cols-4">
                @foreach($levels as $target => $experience)
                    <a href="{{ route('settings.spirit-tree.index', ['level' => $target]) }}"
                       @if($target === $level) aria-current="page" @endif
                       @class(['flex min-h-11 items-center justify-center gap-0.5 rounded border text-sm',
                           'border-emerald-900 bg-emerald-900 text-white' => $target === $level,
                           'border-slate-200 hover:bg-slate-100' => $target !== $level])>
                        @if($configured->has($target))
                            <span aria-hidden="true" @class(['text-[9px]', 'text-emerald-700' => $target !== $level])>◆</span>
                            <span class="sr-only">奉納条件あり</span>
                        @endif
                        Lv.{{ $target }}
                    </a>
                @endforeach
            </div>
        </nav>
        <form class="rounded-md border border-slate-200 bg-white p-3 sm:p-5" method="post" id="tree-conditions"
              action="{{ route('settings.spirit-tree.update', ['level' => $level]) }}">
            @csrf @method('PUT')
            <input type="hidden" name="version" value="{{ $version }}">
            <div class="flex flex-wrap items-center justify-between gap-2">
                {{-- 直前のレベルから必要な分を見出しの隣に置き、累計と区別する。 --}}
                <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1">
                    <h2 class="text-lg font-bold">Lv.{{ $level - 1 }} → Lv.{{ $level }}</h2>
                    <span class="whitespace-nowrap font-semibold text-emerald-800">必要EXP　{{ number_format($requiredExp) }}</span>
                </div>
                <span class="whitespace-nowrap text-sm text-slate-700">必要な累計EXP　{{ number_format($levels[$level]) }}</span>
            </div>
            <p class="my-3 text-sm leading-6 text-slate-600">同じ分類・グレードなら、異なる品名でも合算します。数字を入れた条件はすべて達成する必要があります。</p>
            <table class="w-full table-fixed text-sm">
                <caption class="sr-only">Lv.{{ $level }}に必要な奉納数</caption>
                <thead class="bg-slate-100">
                    <tr>
                        <th scope="col" class="w-2/5 px-1 py-3 text-left">グレード</th>
                        @foreach($sources as $label)<th scope="col" class="py-3">{{ $label }}</th>@endforeach
                    </tr>
                </thead>
                <tbody>
                @foreach($grades as $grade => $gradeName)
                    <tr class="border-b border-slate-200">
                        <th scope="row" class="px-1 text-left font-medium">{{ $gradeName }}</th>
                        @foreach($sources as $source => $label)
                            @php($input = $restore ? old("requirements.$source.$grade") : ($current[$source][$grade] ?? 0))
                            <td class="px-1 py-2 text-center">
                                <input type="number" name="requirements[{{ $source }}][{{ $grade }}]"
                                    aria-label="{{ $label }}の{{ $gradeName }}の必要数" data-label="{{ $label }}の{{ $gradeName }}"
                                    inputmode="numeric" min="0" max="{{ $maxCount }}" step="1" placeholder="0"
                                    value="{{ is_scalar($input) ? $input : '' }}"
                                    @class(['w-full max-w-28 rounded border px-1 py-2 text-right tabular-nums',
                                        'border-red-500' => $errors->has("requirements.$source.$grade"),
                                        'border-slate-300' => ! $errors->has("requirements.$source.$grade")])>
                            </td>
                        @endforeach
                    </tr>
                @endforeach
                </tbody>
            </table>
            <p class="mt-3 text-sm text-slate-600">空欄・0個は条件なし。各欄は最大{{ number_format($maxCount) }}個です。</p>
            {{-- 保存する条件の対象期間と、既存の村への影響を確定前に伝える。 --}}
            <div class="my-4 border-l-2 border-amber-500 bg-amber-50 p-3 text-sm leading-6 text-amber-950">
                <p>Lv.{{ max(1, $level - 5) }}〜{{ $level - 1 }} の間に村人が奉納した分を合算します。必要EXPが先に貯まると、残りの素材が揃うまで成長が止まります。</p>
                <p>保存後の成長判定には、それまでの奉納分も含めます。すでにLv.{{ $level }}に到達した村のレベルは下がりません。</p>
            </div>
            <div class="flex items-center justify-between gap-4">
                <button type="reset" class="py-2 text-sm text-slate-600 underline">入力を戻す</button>
                <button type="submit" class="rounded bg-emerald-900 px-4 py-3 text-sm font-semibold text-white hover:bg-emerald-800">Lv.{{ $level }}の条件を保存</button>
            </div>
        </form>
    </div>
</main>
<script>
    // 全条件を外す場合も含めて、確定前に対象レベルと必要な内訳をまとめて確認する。
    document.getElementById('tree-conditions').addEventListener('submit', event => {
        const conditions = Array.from(event.currentTarget.querySelectorAll('[data-label]'))
            .filter(input => input.valueAsNumber > 0)
            .map(input => input.dataset.label + '　' + input.valueAsNumber.toLocaleString('ja-JP') + '個');
        const detail = conditions.length ? conditions.join('\n') : '奉納条件なし（EXPのみ）';
        if (!window.confirm('全村のLv.{{ $level }}の成長条件を保存しますか？\n\n' + detail)) event.preventDefault();
    });
</script>
</body>
</html>

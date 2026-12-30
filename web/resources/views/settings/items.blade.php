<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>アイテムマスタ管理 | Hivee</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-slate-50 text-slate-900">
<main class="mx-auto max-w-6xl px-4 py-8">
    <a href="{{ route('settings.index') }}" class="text-sm text-slate-600 underline">設定に戻る</a>
    {{-- 地形単位で比較するときは、カテゴリやページを切り替えずに一覧へ移れる。 --}}
    <header class="my-5 flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-bold">アイテムマスタ管理</h1>
        <a class="text-sm text-emerald-800 underline" href="{{ route('settings.terrain-drops.index') }}">地形別ドロップ一覧</a>
    </header>
    <form method="get" action="{{ route('settings.items.index') }}" class="mb-4 flex flex-wrap items-end gap-3 text-sm">
        <label class="grid gap-1">カテゴリ
            <select name="category" class="rounded border border-slate-300 bg-white px-3 py-2">
                <option value="">すべて</option>
                @foreach ($categories as $entry)
                    <option value="{{ $entry->code }}" @selected($category === $entry->code)>{{ $entry->name }}</option>
                @endforeach
            </select>
        </label>
        <label class="grid gap-1">表示件数
            <select name="per_page" class="rounded border border-slate-300 bg-white px-3 py-2">
                @foreach ($pageSizes as $size)
                    <option value="{{ $size }}" @selected($items->perPage() === $size)>{{ $size }}件</option>
                @endforeach
            </select>
        </label>
        <button class="rounded bg-slate-800 px-4 py-2 text-white">表示</button>
        <span class="ml-auto py-2 text-slate-600">
            全{{ number_format($items->total()) }}件
            @if ($items->count())（{{ $items->firstItem() }}～{{ $items->lastItem() }}件目）@endif
        </span>
    </form>
    @if (session('status'))
        <p role="status" class="mb-3 rounded bg-green-50 p-3 text-green-800">{{ session('status') }}</p>
    @endif
    @if ($errors->any())
        <p role="alert" class="mb-3 rounded bg-red-50 p-3 text-red-800">{{ $errors->first() }}</p>
    @endif
    <div class="overflow-x-auto rounded border border-slate-200 bg-white">
        <table class="w-full text-left text-sm">
            <thead class="whitespace-nowrap bg-slate-100 text-slate-700">
                <tr><th scope="col" class="p-3">アイテム</th><th scope="col" class="p-3">カテゴリ</th>
                    <th scope="col" class="p-3">レアリティ</th><th scope="col" class="p-3 text-right">単位重量</th>
                    <th scope="col" class="p-3">販売価格（コイン）</th><th scope="col" class="p-3">倉庫からの廃棄</th></tr>
            </thead>
            <tbody>
            @forelse ($items as $item)
                @php
                    $image = 'assets/images/items/'.rawurlencode($item->category->code).'/'.rawurlencode($item->code).'.webp';
                    $price = $prices->get($item->id);
                    [$grade, $gradeColor] = match ($item->rarity) {
                        'normal' => ['ノーマル', 'text-stone-600'],
                        'rare' => ['レア', 'text-sky-700'],
                        'super_rare' => ['スーパーレア', 'text-violet-700'],
                        'epic' => ['エピック', 'text-amber-700'],
                        default => [$item->rarity, 'text-slate-700'],
                    };
                @endphp
                <tr class="border-t border-slate-200">
                    <th scope="row" class="p-3">
                        <div class="flex min-w-48 items-center gap-3">
                            @if (is_file(public_path($image)))
                                <img src="{{ asset($image) }}" width="48" height="48" alt="" loading="lazy" class="size-12 shrink-0 rounded border border-slate-200 object-contain">
                            @else
                                <span class="grid size-12 shrink-0 place-items-center rounded bg-slate-100 text-xs font-normal text-slate-500">画像なし</span>
                            @endif
                            <div>
                                <span>{{ $item->name }}</span>
                                <span class="block break-all text-xs font-normal text-slate-500">#{{ $item->id }} · {{ $item->code }}</span>
                                @if ($item->description)<span class="mt-1 block font-normal text-slate-600">{{ $item->description }}</span>@endif
                            </div>
                        </div>
                    </th>
                    <td class="p-3">
                        {{ $item->category->name }}
                        @if ($item->category->code === 'harvest')
                            <span class="block text-xs text-slate-600">収穫地形：{{ $item->harvestSlots->sortBy('terrain_code')->pluck('terrain.name')->filter()->unique()->implode('・') ?: '未設定' }}</span>
                        @endif
                    </td>
                    <td class="whitespace-nowrap p-3 {{ $gradeColor }}">{{ $grade }}</td>
                    <td class="p-3 text-right tabular-nums">{{ number_format($item->unit_weight) }}</td>
                    <td class="p-3">
                        @if ($prices->has($item->id))
                            <form method="post" action="{{ route('settings.items.price', ['item' => $item->id, 'category' => $category, 'per_page' => $items->perPage(), 'page' => $items->currentPage()]) }}" class="flex items-center gap-2">
                                @csrf
                                @method('PUT')
                                <input type="hidden" name="expected_price" value="{{ $price }}">
                                <input type="number" name="price" value="{{ $price }}" placeholder="未設定" min="1" max="{{ $maxPrice }}" step="1" required
                                       aria-label="{{ $item->name }}の販売価格" class="w-24 rounded border border-slate-300 px-2 py-1 text-right tabular-nums">
                                <button class="whitespace-nowrap rounded border border-slate-300 px-3 py-1 hover:bg-slate-100" aria-label="{{ $item->name }}の価格を更新">更新</button>
                            </form>
                        @else
                            <span class="text-slate-500">非売品</span>
                        @endif
                    </td>
                    <td class="p-3">
                        {{-- 全品目でマスタ上の廃棄可否を使う。ショップの販売設定とは独立して変更できる。 --}}
                        <form method="post" action="{{ route('settings.items.discardable', ['item' => $item->id, 'category' => $category, 'per_page' => $items->perPage(), 'page' => $items->currentPage()]) }}" class="flex items-center gap-2">
                            @csrf
                            @method('PUT')
                            <select name="is_discardable" aria-label="{{ $item->name }}の廃棄可否" class="rounded border border-slate-300 p-1">
                                <option value="1" @selected($item->is_discardable)>可</option>
                                <option value="0" @selected(!$item->is_discardable)>不可</option>
                            </select>
                            <button class="whitespace-nowrap rounded border border-slate-300 px-3 py-1 hover:bg-slate-100" aria-label="{{ $item->name }}の廃棄設定を保存">保存</button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="p-4 text-center">該当するアイテムはありません。</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if ($items->hasPages())
        <nav aria-label="アイテム一覧のページ" class="mt-4 flex flex-wrap items-center justify-center gap-4 text-sm">
            @if ($items->previousPageUrl())<a class="underline" rel="prev" href="{{ $items->previousPageUrl() }}">前へ</a>@endif
            <span>{{ $items->currentPage() }} / {{ $items->lastPage() }} ページ</span>
            @if ($items->nextPageUrl())<a class="underline" rel="next" href="{{ $items->nextPageUrl() }}">次へ</a>@endif
        </nav>
    @endif
</main>
</body>
</html>

<!doctype html>
<html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>セット商品の編集 | Hivee 設定</title>@vite('resources/css/app.css')</head>
<body class="bg-slate-50 text-slate-900"><main class="mx-auto max-w-2xl p-5">
    <a class="underline" href="{{ route('settings.bundles.index') }}">セット商品一覧に戻る</a>
    <h1 class="my-4 text-2xl font-bold">{{ $bundle->exists ? 'セット商品の編集' : 'セット商品の追加' }}</h1>
    @if($errors->any())<ul class="text-red-700" role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
    <form class="grid gap-4 rounded border bg-white p-4 [&_input]:rounded [&_input]:border [&_input]:p-1 [&_select]:rounded [&_select]:border [&_select]:p-1" method="post"
        action="{{ $bundle->exists ? route('settings.bundles.update', $bundle) : route('settings.bundles.store') }}">
        @csrf @if($bundle->exists) @method('PUT') @endif
        <label>販売コード <input name="code" value="{{ old('code', $bundle->code) }}" pattern="[a-z0-9][a-z0-9_]*" maxlength="100" required @readonly($bundle->exists)></label>
        <small>画像は /assets/images/shop/bundles/販売コード.webp（256 × 256）</small>
        <label>セット名 <input name="name" value="{{ old('name', $bundle->name) }}" maxlength="100" required></label>
        <label>価格（コイン） <input name="price" type="number" min="1" value="{{ old('price', $bundle->price) }}" required></label>
        <label>備考 <input class="w-full" name="note" value="{{ old('note', $bundle->note) }}" maxlength="255"></label>
        <small>「単品購入より{savings}コインお得」と入力すると、現在の単品価格から差額を計算します。</small>
        <div class="flex flex-wrap gap-3">
            <label>販売開始日 <input type="date" name="starts_on" value="{{ old('starts_on', $bundle->starts_on) }}"></label>
            <label>販売終了日 <input type="date" name="ends_on" value="{{ old('ends_on', $bundle->ends_on) }}"></label>
        </div>
        <small>期間は日本時間で、終了日の当日中まで販売します。日付は片方ずつでも指定できます。</small>
        <label>期間内の1人あたり購入上限 <input type="number" name="purchase_limit" min="1" placeholder="無制限" value="{{ old('purchase_limit', $bundle->purchase_limit) }}"></label>
        <fieldset><legend class="font-semibold">セットの中身</legend>
            <div id="lines" class="grid gap-2"></div>
            <button id="add-line" type="button" class="mt-2 underline">品目を追加</button>
        </fieldset>
        <input type="hidden" name="is_active" value="0">
        <label><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $bundle->is_active))> ショップで販売する</label>
        <button class="rounded bg-slate-800 px-4 py-2 text-white">保存する</button>
    </form>
    <template id="line"><div class="flex flex-wrap items-center gap-2">
        <select required aria-label="品目"><option value="">品目を選択</option>@foreach($items as $item)<option value="{{ $item->id }}">{{ $item->name }}</option>@endforeach</select>
        <input required aria-label="セット内の個数" class="w-20" type="number" min="1" value="1"> 個
        <button type="button" class="underline">外す</button>
    </div></template>
    <script>
        let nextLine = 0;
        function addLine(values = {}) {
            const row = document.querySelector('#line').content.firstElementChild.cloneNode(true);
            const name = 'items[' + nextLine++ + ']';
            const select = row.querySelector('select'), quantity = row.querySelector('input');
            select.name = name + '[item_id]'; select.value = values.item_id ?? '';
            quantity.name = name + '[quantity]'; quantity.value = values.quantity ?? 1;
            row.querySelector('button').addEventListener('click', () => row.remove());
            document.querySelector('#lines').append(row);
        }
        const contents = {{ Illuminate\Support\Js::from(array_values((array)old('items', $lines))) }};
        (contents.length ? contents : [{}]).forEach(addLine);
        document.querySelector('#add-line').addEventListener('click', () => addLine());
    </script>
</main></body></html>

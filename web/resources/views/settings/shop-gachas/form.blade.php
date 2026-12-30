<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ガチャ枠の設定 | Hivee</title>@vite('resources/css/app.css')</head>
<body class="bg-slate-50"><main class="mx-auto max-w-3xl p-5">
    <a class="underline" href="{{ route('settings.gachas.index') }}">有料ガチャ管理に戻る</a>
    <h1 class="my-4 text-2xl font-bold">{{ $gacha->exists ? 'ガチャ枠の編集' : 'ガチャ枠の追加' }}</h1>
    @if($errors->any())<ul role="alert" class="text-red-800">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
    <form method="post" action="{{ $gacha->exists ? route('settings.gachas.update', $gacha) : route('settings.gachas.store') }}"
        class="grid gap-4 rounded border bg-white p-4 [&_input]:rounded [&_input]:border [&_input]:p-1 [&_select]:rounded [&_select]:border [&_select]:p-1">
        @csrf @if($gacha->exists) @method('PUT') @endif
        <label>ガチャ名 <input required maxlength="100" name="name" value="{{ old('name', $gacha->name) }}"></label>
        <div class="flex flex-wrap gap-3">
            <label>表示順 <input class="w-20" type="number" name="position" min="0" required value="{{ old('position', $gacha->position ?? 0) }}"></label>
            <label>1回の価格 <input class="w-28" type="number" name="price" min="1" max="2147483647" value="{{ old('price', $gacha->price) }}"> コイン</label>
            <span class="self-center text-sm">10連は9回分の価格</span>
        </div>
        <div class="flex flex-wrap gap-3">
            <label>開始日 <input type="date" name="starts_on" value="{{ old('starts_on', $gacha->starts_on) }}"></label>
            <label>終了日 <input type="date" name="ends_on" value="{{ old('ends_on', $gacha->ends_on) }}"></label>
        </div>
        <p class="text-sm">期間は日本時間。期限なしの場合は終了日を空欄にしてください。</p>
        <fieldset><legend class="mb-2 font-bold">抽選内訳</legend>
            <div id="prizes" class="grid gap-2"></div>
            <div class="mt-2 flex justify-between"><button type="button" id="add" class="underline">景品を追加</button>
                <output id="total" aria-live="polite"></output></div>
        </fieldset>
        <input type="hidden" name="is_active" value="0">
        <label><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $gacha->is_active))> ショップで公開する</label>
        <button class="rounded bg-slate-800 px-3 py-2 text-white">保存する</button>
    </form>
    <template id="line"><div class="flex flex-wrap items-center gap-2">
        <select required aria-label="景品"><option value="">品目を選択</option>@foreach($items as $item)<option value="{{ $item->id }}">{{ $item->name }}</option>@endforeach</select>
        <label>確率 <input class="w-24" required type="number" min="0.01" max="100" step="0.01" data-field="percent"> %</label>
        <label>順番 <input class="w-20" required type="number" min="0" data-field="position"></label>
        <button type="button" class="underline">外す</button></div></template>
    <script>
        const prizes = document.querySelector('#prizes');
        let index = 0;
        function total() {
            const sum = Array.from(prizes.querySelectorAll('[data-field=percent]')).reduce((n, input) => n + Math.round(Number(input.value) * 100), 0);
            document.querySelector('#total').textContent = '合計 ' + sum / 100 + ' / 100%';
        }
        function add(values = {}) {
            const row = document.querySelector('#line').content.firstElementChild.cloneNode(true);
            const prefix = 'prizes[' + index++ + ']';
            const select = row.querySelector('select');
            select.name = prefix + '[item_id]'; select.value = values.item_id ?? '';
            for (const input of row.querySelectorAll('input')) {
                const field = input.dataset.field;
                input.name = prefix + '[' + field + ']';
                input.value = values[field] ?? (field === 'position' ? index * 10 : '');
            }
            row.querySelector('button').onclick = () => { row.remove(); total(); };
            prizes.append(row); total();
        }
        const lines = {{ Illuminate\Support\Js::from(array_values((array) (session()->hasOldInput() ? old('prizes', []) : $lines))) }};
        lines.forEach(add); total();
        prizes.oninput = total;
        document.querySelector('#add').onclick = () => add();
    </script>
</main></body></html>

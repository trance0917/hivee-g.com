<!doctype html>
<html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>連続ログインボーナス | Hivee 設定</title>@vite('resources/css/app.css')</head>
<body class="bg-slate-50 text-slate-900"><main class="mx-auto max-w-3xl p-5">
    <a class="underline" href="{{ route('settings.index') }}">設定に戻る</a>
    <h1 class="my-4 text-2xl font-bold">連続ログインボーナス</h1>
    <form method="get" class="mb-4 flex flex-wrap items-center gap-2">
        <label>連続日数 <input name="day" type="number" min="1" max="4294967295" value="{{ $day ?: '' }}" required class="w-28 rounded border px-2 py-1"></label>
        <button class="rounded border px-3 py-1">この日の報酬を開く</button>
        <a class="ml-auto underline" href="{{ route('settings.login-bonuses.index') }}">既定報酬を開く</a>
    </form>
    @if(session('status'))<p role="status" class="my-2 text-green-800">{{ session('status') }}</p>@endif
    @if($errors->any())<ul role="alert" class="my-2 text-red-800">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
    <section class="space-y-3 rounded border bg-white p-4">
        <h2 class="font-bold">{{ $day ? number_format($day).'日目の報酬' : '既定報酬' }}</h2>
        @if(!$day)<p class="text-sm">個別の設定がない日に、この組み合わせを付与します。</p>
        @elseif(!$schedule->has($day))<p class="text-sm">現在は既定報酬です。保存すると、この日専用の報酬になります。</p>@endif
        <form action="{{ route('settings.login-bonuses.save', ['day' => $day]) }}" method="post">
            @csrf @method('PUT') <input type="hidden" name="day" value="{{ $day }}">
            <div id="reward-lines" class="space-y-2"></div>
            <div class="mt-3 flex justify-between gap-2">
                <button type="button" id="add-reward" class="underline">品目を追加</button>
                <button class="rounded bg-slate-800 px-4 py-2 text-white">報酬を保存</button>
            </div>
        </form>
        @if($day && $schedule->has($day))
            <form action="{{ route('settings.login-bonuses.remove', ['day' => $day]) }}" method="post">
                @csrf @method('DELETE')<input type="hidden" name="day" value="{{ $day }}">
                <button class="text-sm text-red-800 underline">この日の設定を外して既定報酬に戻す</button>
            </form>
        @endif
    </section>
    <h2 class="mt-6 font-bold">登録済みの報酬</h2>
    <table class="mt-2 w-full text-left text-sm"><thead><tr><th>連続日数</th><th>付与する品目</th><th></th></tr></thead><tbody>
    @foreach($schedule as $n => $rewards)
        <tr class="border-t"><th class="py-2">{{ $n ? number_format($n).'日目' : '既定' }}</th>
            <td>{{ $rewards->map(fn($i) => $i->name.' ×'.number_format($i->quantity))->implode('、') }}</td>
            <td><a class="underline" href="{{ route('settings.login-bonuses.index', ['day' => $n]) }}">編集</a></td></tr>
    @endforeach
    </tbody></table>
    <template id="reward-line"><div class="flex flex-wrap items-center gap-2">
        <select required aria-label="品目" class="max-w-full rounded border p-1"><option value="">品目を選択</option>
            @foreach($items as $item)<option value="{{ $item->id }}">{{ $item->name }}</option>@endforeach
        </select>
        <label><input required type="number" min="1" max="65535" class="w-20 rounded border p-1"> 個</label>
        <button type="button" class="text-sm underline">外す</button>
    </div></template>
    <script>
        let index = 0;
        function addReward(values = {}) {
            const row = document.querySelector('#reward-line').content.firstElementChild.cloneNode(true);
            const name = 'items[' + index++ + ']';
            const item = row.querySelector('select'), quantity = row.querySelector('input');
            item.name = name + '[item_id]'; item.value = values.item_id ?? '';
            quantity.name = name + '[quantity]'; quantity.value = values.quantity ?? 1;
            row.querySelector('button').onclick = () => row.remove();
            document.querySelector('#reward-lines').append(row);
        }
        const rows = {{ Illuminate\Support\Js::from(array_values((array) old('items', $schedule->get($day, collect())->all()))) }};
        (rows.length ? rows : [{}]).forEach(addReward);
        document.querySelector('#add-reward').onclick = () => addReward();
    </script>
</main></body></html>

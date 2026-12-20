<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>通算ログインボーナス | Hivee 設定</title>
    @vite('resources/css/app.css')
    @include('settings.login-bonuses.style')
</head>
<body>
@php
    // 一覧と編集欄で、同じ品目の画像・効果を参照する。
    $catalog = collect($items)->keyBy('id');
    $number = (int) old('select_count', $current->first()?->select_count ?? 1);
@endphp
<main>
    <a class="back" href="{{ route('settings.index') }}">‹　設定に戻る</a>
    <h1>通算ログインボーナス</h1>
    <p class="sub">ログインしない日があっても、次回は続きの日数から進みます。受取済みの報酬は変わりません。</p>

    <form method="get" class="day-nav">
        <label>通算 <input name="day" type="number" min="1" max="4294967295" value="{{ $day ?: '' }}" placeholder="1" required> 日目</label>
        <button class="secondary">開く</button>
        <a class="text-link" href="{{ route('settings.login-bonuses.index') }}">既定報酬を開く</a>
    </form>
    @if(session('status'))<p role="status" class="notice">{{ session('status') }}</p>@endif
    @if($errors->any())
        <ul role="alert" class="notice warning">
            @foreach(array_unique($errors->all()) as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    @endif

    <section class="panel editor">
        <form action="{{ route('settings.login-bonuses.save', ['day' => $day]) }}" method="post" id="reward-form">
            @csrf @method('PUT')
            <input type="hidden" name="day" value="{{ $day }}">
            <div class="editor-heading">
                <div>
                    <h2>{{ $day ? number_format($day).'日目の報酬' : '既定報酬' }}</h2>
                    @if(!$day)<p class="sub">個別の設定がない日に適用します。</p>
                    @elseif(!$schedule->has($day))<p class="sub">既定報酬を表示中です。保存するとこの日専用の設定になります。</p>@endif
                </div>
                <button type="button" id="add-reward" aria-haspopup="dialog" aria-controls="item-picker" class="choose">
                    <svg aria-hidden="true" width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6">
                        <rect x="2" y="2" width="6" height="6" rx="1"/><rect x="12" y="2" width="6" height="6" rx="1"/>
                        <rect x="2" y="12" width="6" height="6" rx="1"/><path d="M15 11v8m-4-4h8"/>
                    </svg>
                    アイテムを選ぶ
                </button>
            </div>
            <div class="caption">報酬の候補 <span id="candidate-count" aria-live="polite"></span> / {{ $maxChoices }} 種類</div>
            <div id="reward-lines"></div>
            <p id="empty-rewards" class="sub" hidden>「アイテムを選ぶ」から候補を追加してください。</p>
            <p id="too-many" hidden class="warning">保存するには候補を{{ $maxChoices }}種類以内に減らしてください。</p>
            <div class="editor-footer">
                <fieldset id="select-count" aria-label="選べる種類数">
                    <span>選べる種類数</span>
                    @for($n = 1; $n <= $maxSelect; $n++)
                        <label>
                            <input type="radio" name="select_count" value="{{ $n }}" @checked($number === $n) required>
                            <span>{{ $n }}種類</span>
                        </label>
                    @endfor
                </fieldset>
                <button id="save-reward" class="primary" disabled>報酬を保存</button>
            </div>
        </form>
        @if($day && $schedule->has($day))
            <form action="{{ route('settings.login-bonuses.remove', ['day' => $day]) }}" method="post">
                @csrf @method('DELETE')<input type="hidden" name="day" value="{{ $day }}">
                <button class="text-link reset-day">この日の設定を外して既定報酬に戻す</button>
            </form>
        @endif
    </section>

    <h2 class="list-heading">登録済みの報酬</h2>
    <div class="panel schedule">
        <table>
            <thead><tr><th scope="col">通算</th><th scope="col">選択数</th><th scope="col">報酬の候補</th><th scope="col"></th></tr></thead>
            <tbody>
            @foreach($schedule as $n => $rewards)
                <tr @if($day === (int) $n) aria-current="true" @endif>
                    <th scope="row">{{ $n ? number_format($n).'日目' : '既定' }}</th>
                    <td>{{ $rewards->count() }}候補から <b>{{ $rewards->first()->select_count }}種類</b></td>
                    <td>
                        <div class="listing">
                            @foreach($rewards as $entry)
                                @php($item = $catalog->get($entry->item_id))
                                <button type="button" data-peek="{{ $entry->item_id }}" aria-label="{{ $entry->name }} ×{{ number_format($entry->quantity) }} の詳細">
                                    <span class="picture" data-grade="{{ $item['rarity'] }}">
                                        <img alt="" width="36" height="36" loading="lazy" src="{{ $item['image'] }}">
                                    </span>
                                    <span class="list-name">{{ $entry->name }}</span> ×{{ number_format($entry->quantity) }}
                                </button>
                            @endforeach
                        </div>
                    </td>
                    <td><a class="text-link" aria-label="{{ $n ? $n.'日目' : '既定報酬' }}を編集" href="{{ route('settings.login-bonuses.index', ['day' => $n]) }}">編集</a></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</main>
@include('settings.login-bonuses.picker')
</body>
</html>

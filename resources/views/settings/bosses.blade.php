<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>ボス討伐の管理 | Hivee</title>
    @vite(['resources/css/app.css', 'resources/js/settings/bosses.ts'])
    @include('settings.bosses.style')
</head>
<body>
<main>
    <a href="{{ route('settings.index') }}">‹ 設定</a>
    <header class="title-row">
        <h1>ボス討伐の管理</h1>
        <button class="primary" type="button" data-add><span aria-hidden="true">＋</span> 追加</button>
    </header>
    @if(session('message'))<p class="success" role="status">{{ session('message') }}</p>@endif
    @foreach($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach

    {{-- ページ送りや再読み込みでも検索条件を引き継ぐ。 --}}
    <form method="get" class="filters panel" action="{{ route('settings.bosses') }}">
        <label>ボス
            <select name="code">
                <option value="">すべて</option>
                @foreach($all as $key => $row)
                    <option value="{{ $key }}" @selected(($filters['code'] ?? '') === $key)>{{ $row[0] }}</option>
                @endforeach
            </select>
        </label>
        <label>状態
            <select name="status">
                <option value="">すべて</option>
                @foreach($states as $key => $label)
                    <option value="{{ $key }}" @selected(($filters['status'] ?? '') === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="search">出現マス
            <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="80" placeholder="村名・H3 ID">
        </label>
        <label>開始日（から）<input type="date" name="from" value="{{ $filters['from'] ?? '' }}"></label>
        <label>開始日（まで）<input type="date" name="to" value="{{ $filters['to'] ?? '' }}"></label>
        <div class="filter-actions">
            <button type="submit">絞り込む</button>
            <a href="{{ route('settings.bosses') }}">クリア</a>
        </div>
    </form>

    <div class="title-row">
        <h2>開催一覧 <span class="count">{{ number_format($events->total()) }}件</span></h2>
        <small>日時はすべて日本時間</small>
    </div>
    @php($date = fn ($at) => \Carbon\CarbonImmutable::createFromTimestamp($at, \App\Services\Bosses\BossSetup::ZONE)->format('Y/m/d H:i'))
    <div class="panel">
        @if($events->isEmpty())
            <div class="empty">
                @if(count(array_filter($filters, fn ($value) => $value !== null)))
                    <p>条件に合う開催はありません。</p>
                    <a href="{{ route('settings.bosses') }}">絞り込みを解除</a>
                @else
                    <p>まだ開催はありません。</p>
                    <small>「追加」からボスを選んで出現を予約できます。</small>
                @endif
            </div>
        @else
            <table class="events">
                <thead><tr>
                    <th>ボス</th><th>状態</th><th>出現マス</th><th>出現開始 〜 終了予定</th>
                    <th>残りHP / 最大HP</th><th>次回戦闘 / 結果</th><th>操作</th>
                </tr></thead>
                <tbody>
                @foreach($events as $event)
                    @php($rules = $event->rules)
                    <tr>
                        <td class="boss-cell">
                            <div class="portrait">
                                {{-- 旧開催と同じコードで妖怪の立ち絵を更新する。 --}}
                                <img alt="" loading="lazy" src="/assets/images/yokai/{{ $rules['code'] }}.webp">
                                <div><strong>{{ $rules['name'] }}</strong><small>#{{ $event->id }}</small></div>
                            </div>
                        </td>
                        <td class="state-cell"><span class="badge {{ $event->event_state }}">{{ $states[$event->event_state] }}</span></td>
                        <td data-label="出現マス">
                            {{ $event->village_name ?: $rules['area'] }}<small>{{ $event->hex_id }}</small>
                        </td>
                        <td data-label="開催期間">
                            {{ $date($event->starts_at) }}<small>〜 {{ $date($event->ends_at) }}</small>
                        </td>
                        <td data-label="残りHP">
                            {{ number_format($event->hp) }} / {{ number_format($rules['hp']) }}
                            <progress aria-label="残りHP" value="{{ $event->hp }}" max="{{ $rules['hp'] }}"></progress>
                        </td>
                        <td data-label="戦闘">
                            @if($event->ended_at)
                                {{ $date($event->ended_at) }}<small>終了</small>
                            @elseif($event->event_state === 'settling')
                                最終戦を集計中
                            @else
                                {{ $date($event->next_at) }}<small>{{ $event->period / 60 }}分ごと</small>
                            @endif
                        </td>
                        <td class="action-cell">
                            <button type="button" data-copy="{{ $event->id }}" aria-label="{{ $rules['name'] }} #{{ $event->id }} を複製">複製</button>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>
    {{ $events->links() }}
</main>

{{-- 読み込みや保存の失敗時も一覧と入力内容を維持する。 --}}
<dialog id="editor" aria-labelledby="editor-title" data-url="{{ route('settings.bosses.form') }}">
    <header class="title-row">
        <h2 id="editor-title">ボスの追加</h2>
        <button type="button" class="close" aria-label="閉じる" data-close>×</button>
    </header>
    <div id="editor-body"></div>
    <p id="notice" role="status" hidden></p>
    <footer>
        <button type="button" id="save-as">テンプレートとして保存</button>
        <button type="submit" form="boss-form" class="primary">出現を登録</button>
    </footer>
</dialog>
<dialog id="naming" aria-labelledby="naming-title">
    <form id="template-form" method="post" action="{{ route('settings.bosses.templates.store') }}">
        <header class="title-row">
            <h2 id="naming-title">テンプレートとして保存</h2>
            <button type="button" class="close" aria-label="閉じる" data-close>×</button>
        </header>
        <div class="name-body">
            <label>テンプレート名<input autofocus required maxlength="60" name="template_name" placeholder="例：週末・上級向け"></label>
            <small>入力中の日時や場所も保存します。出現は登録されません。</small>
            <p role="alert" hidden></p>
        </div>
        <footer>
            <button type="button" data-close>キャンセル</button>
            <button type="submit" class="primary">保存する</button>
        </footer>
    </form>
</dialog>
{{-- 地図を閉じるだけなら元のマスを維持し、確定したときだけ編集中の追加フォームに反映する。 --}}
<dialog id="location-picker" aria-labelledby="map-title">
    <header class="title-row">
        <h2 id="map-title">出現マスを選択</h2>
        <button type="button" class="close" aria-label="閉じる" data-close>×</button>
    </header>
    <form id="cell-search" action="{{ route('settings.bosses.cells') }}">
        <input type="search" name="q" required maxlength="64" aria-label="場所を検索" placeholder="村名・地形・H3 IDで検索">
        <button type="submit">検索</button>
    </form>
    <div id="cell-results" hidden></div>
    <div id="cell-map"></div>
    <div class="map-info">
        <p id="cell-status" role="status"></p>
        <strong id="cell-choice"></strong>
        <small id="cell-detail"></small>
    </div>
    <footer>
        <button type="button" data-close>キャンセル</button>
        <button type="button" class="primary" id="confirm-cell" disabled>このマスに決定</button>
    </footer>
</dialog>
@include('settings.bosses.script')
</body>
</html>

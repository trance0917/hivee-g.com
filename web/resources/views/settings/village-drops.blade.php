<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>村独自ドロップ | Hivee 設定</title>
    @vite(['resources/css/app.css', 'resources/js/settings/villageDrops.ts'])
    @include('settings.village-drops.style')
</head>
<body>
@php
    // 同じ村でも、収穫方法を切り替えたら別の確率・在庫を読み込む。
    $methods = ['fairy' => '妖精の遠征', 'gps' => 'GPS収穫'];
    $grades = ['normal' => 'ノーマル', 'rare' => 'レア'];
    $listQuery = ['q' => $q, 'page' => $villages->currentPage()];
@endphp
<main>
    <a href="{{ route('settings.index') }}">‹　設定に戻る</a>
    <h1>村独自ドロップ</h1>
    <p class="note">通常の収穫に加え、村独自品を1回だけ抽選します。妖精の遠征とGPS収穫で、確率と在庫を別々に設定できます。</p>
    @if(session('status'))<p class="notice" role="status">{{ session('status') }}</p>@endif
    @if($errors->any())
        <div class="notice error" role="alert">
            @foreach(array_unique($errors->all()) as $message)<p>{{ $message }}</p>@endforeach
            <p>最新の設定を表示しています。残数を確認してから再編集してください。</p>
        </div>
    @endif

    @if($village)
        <section class="sheet" aria-labelledby="selected-village">
            <header class="heading">
                <div>
                    <h2 id="selected-village">{{ $village->name }}</h2>
                    <p class="note">{{ $village->terrain_name }}　{{ $village->hex_id }}</p>
                </div>
                <div class="heading">
                    <button type="button" data-village-map data-hex="{{ $village->hex_id }}" data-name="{{ $village->name }}"
                            data-terrain="{{ $village->terrain_name }}" aria-haspopup="dialog" aria-controls="village-map-picker">地図で見る</button>
                    <a href="#villages">ほかの村を探す</a>
                </div>
            </header>
            <nav class="methods" aria-label="収穫方法">
                @foreach($methods as $key => $label)
                    <a href="{{ route('settings.village-drops.index', ['hex' => $village->hex_id, 'source' => $key] + $listQuery) }}"
                       @if($source === $key) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
            <form method="post" id="drop-form" autocomplete="off"
                  action="{{ route('settings.village-drops.save', ['hex' => $village->hex_id, 'source' => $source]) }}">
                @csrf @method('PUT')
                <input type="hidden" name="version" value="{{ $version }}">
                <noscript>この設定の編集にはJavaScriptを有効にしてください。</noscript>
                <div class="summary">
                    <span>設定率の合計 <strong id="total"></strong></span>
                    <span>現在の当選率 <strong id="hit"></strong></span>
                    <span>はずれ <strong id="miss"></strong></span>
                </div>
                <p id="rate-error" class="error" role="alert" hidden>ノーマルとレアの合計を100％以内にしてください。</p>
                <p class="note">在庫のある品目に重みの比率で当選率を割り振ります。枠内の在庫がすべてなくなると、その枠ははずれになります。</p>
                @foreach($grades as $grade => $label)
                    <section class="pool" aria-label="{{ $label }}">
                        <div class="heading">
                            <label class="rate">{{ $label }}
                                <input type="number" name="{{ $grade }}_rate" id="{{ $grade }}-rate" min="0" max="100" step="0.01"
                                       value="{{ $grade === 'normal' ? $normalRate : $rareRate }}" required> %
                            </label>
                            <button type="button" class="add" data-add="{{ $grade }}" aria-label="{{ $label }}に品目を追加"
                                    aria-haspopup="dialog" aria-controls="item-picker">＋ 品目を追加</button>
                        </div>
                        <div id="{{ $grade }}-rows"></div>
                        <p class="note vacant" id="{{ $grade }}-empty">配置されている品目はありません。</p>
                    </section>
                @endforeach
                {{-- PHPの入力数上限で途中までしか送れない場合は保存を拒否する。必ず品目行の後ろに置く。 --}}
                <input type="hidden" name="items_complete" id="items-complete" disabled value="1">
                <footer>
                    <div class="note">
                        <p>新しい品目には残数と同じ数を配置します。配置数には補充分も加算し、残数を減らしても配置数は維持します。</p>
                        <p>設定を解除するには、両方の確率を0％にし、すべての品目を外して保存してください。</p>
                    </div>
                    <button class="save" type="submit" id="save-drops" disabled>{{ $methods[$source] }}の設定を保存</button>
                </footer>
            </form>
        </section>
        @include('settings.village-drops.picker')
    @endif

    <section class="sheet" id="villages" aria-labelledby="list-title">
        <div class="heading">
            <h2 id="list-title">村を探す</h2>
            <button type="button" class="add" data-village-map aria-haspopup="dialog" aria-controls="village-map-picker">
                <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round">
                    <path d="M3 5 9 2l6 3 6-3v17l-6 3-6-3-6 3zM9 2v17m6-14v17"/>
                </svg>
                地図から選ぶ
            </button>
        </div>
        <form class="search" method="get" action="{{ route('settings.village-drops.index') }}">
            <input type="hidden" name="source" value="{{ $source }}">
            <input type="search" name="q" maxlength="64" aria-label="村名・地形名・H3マスID" placeholder="村名・地形名・H3マスID" value="{{ $q }}">
            <button>検索</button>
            @if($q !== '')<a href="{{ route('settings.village-drops.index', ['source' => $source]) }}">解除</a>@endif
        </form>
        <p class="note">{{ number_format($villages->total()) }}件　編集する村と収穫方法を選んでください。緑の印は設定済みです。</p>
        @forelse($villages as $entry)
            <div class="village">
                <div>
                    <strong>{{ $entry->name }}</strong>
                    <p class="note">{{ $entry->terrain_name }}　{{ $entry->hex_id }}</p>
                </div>
                <div class="links">
                    <button type="button" data-village-map data-hex="{{ $entry->hex_id }}" data-name="{{ $entry->name }}"
                            data-terrain="{{ $entry->terrain_name }}" aria-label="{{ $entry->name }}を地図で見る"
                            aria-haspopup="dialog" aria-controls="village-map-picker">地図</button>
                    @foreach($methods as $key => $label)
                        <a href="{{ route('settings.village-drops.index', ['hex' => $entry->hex_id, 'source' => $key] + $listQuery) }}"
                           aria-label="{{ $entry->name }}の{{ $label }}を編集">
                            @if($key === 'fairy' ? $entry->has_fairy : $entry->has_gps)<span aria-label="設定済み">●</span>@endif
                            {{ $label }}
                        </a>
                    @endforeach
                </div>
            </div>
        @empty
            <p class="vacant">該当する村がありません。村名・地形名・H3マスIDの一部を入力してみてください。</p>
        @endforelse
        @if($villages->hasPages())
            @php($pages = $villages->appends(['q' => $q, 'source' => $source])->fragment('villages'))
            <nav class="pages" aria-label="村一覧のページ">
                @if($pages->previousPageUrl())<a href="{{ $pages->previousPageUrl() }}">‹ 前へ</a>@endif
                <span>{{ $pages->currentPage() }} / {{ $pages->lastPage() }}</span>
                @if($pages->nextPageUrl())<a href="{{ $pages->nextPageUrl() }}">次へ ›</a>@endif
            </nav>
        @endif
    </section>
</main>
{{-- 地図を開いただけでは編集中の村を切り替えない。収穫方法の選択後に既存の編集画面へ進む。 --}}
<dialog id="village-map-picker" aria-labelledby="map-title">
    <header class="heading">
        <h2 id="map-title">地図から村を選ぶ</h2>
        <button type="button" aria-label="閉じる" data-close-map>×</button>
    </header>
    <div id="village-map" aria-label="登録済みの村の地図"></div>
    <form class="map-selection" method="get" action="{{ route('settings.village-drops.index') }}">
        <input type="hidden" name="hex" value="">
        <input type="hidden" name="q" value="{{ $q }}">
        <input type="hidden" name="page" value="{{ $villages->currentPage() }}">
        <div aria-live="polite">
            <strong id="map-village"></strong>
            <p class="note" id="map-status"></p>
        </div>
        <div class="links">
            @foreach($methods as $key => $label)
                <button type="submit" class="add" name="source" value="{{ $key }}" disabled>{{ $label }}</button>
            @endforeach
        </div>
    </form>
</dialog>
</body>
</html>

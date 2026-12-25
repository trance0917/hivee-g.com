<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>地形別ドロップ一覧 | Hivee 設定</title>
    @vite(['resources/css/app.css', 'resources/js/settings/terrainDrops.ts'])
    @include('settings.terrain-drops.style')
</head>
<body>
@php
    // 品目の表示用グレードと区別し、列見出しには抽選枠の系統・レア度を使う。
    $groups = [1 => '狩猟', 2 => '採集', 0 => '共通'];
    $grades = ['normal' => 'ノーマル', 'rare' => 'レア', 'super_rare' => 'スーパーレア', 'epic' => 'エピック'];
@endphp
<main>
    <nav aria-label="設定メニュー">
        <a href="{{ route('settings.index') }}">‹ 設定に戻る</a>
        <a href="{{ route('settings.items.index', ['category' => 'harvest']) }}">アイテムマスタ管理</a>
    </nav>
    <header>
        <div>
            <h1>地形別ドロップ一覧</h1>
            <p>妖精の遠征とGPS収穫の共通枠です。品目を押すと詳細を確認し、差し替え案をメモできます。</p>
        </div>
        <button type="button" id="review" class="primary" disabled>候補一覧・コピー <span id="count">0</span></button>
    </header>
    <div class="filters" role="search" aria-label="ドロップの絞り込み">
        <label class="search">検索
            <input type="search" id="query" placeholder="地形・品名・コード・差し替え案" autocomplete="off">
        </label>
        <label>系統
            <select id="group">
                <option value="">すべて</option>
                @foreach ($groups as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label>レア度
            <select id="grade">
                <option value="">すべて</option>
                @foreach ($grades as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label>状態
            <select id="status">
                <option value="">すべて</option>
                <option value="marked">候補あり</option>
                <option value="duplicate">品名の重複</option>
                <option value="no-image">画像なし</option>
                <option value="empty">未設定</option>
            </select>
        </label>
        <button type="button" id="reset">条件をクリア</button>
    </div>
    <div class="summary">
        <p role="status" id="results">{{ count($terrains) }}地形</p>
        <label><input type="checkbox" id="compact"> 文字のみ</label>
    </div>
    <p id="storage-warning" role="alert" hidden>ブラウザに保存できないため、メモはこの画面を閉じる前にコピーしてください。</p>
    {{-- 一覧の絞り込みで隠れた地形も含め、候補を採用した後の重複を知らせる。 --}}
    <p id="conflicts" role="status" hidden></p>
    @if (!$terrains)
        <p class="empty">地形が登録されていません。</p>
    @else
        <div class="sheet" tabindex="0" role="region" aria-label="地形と収穫枠の比較">
            <table aria-label="地形別の狩猟・採集・共通ドロップ">
                <thead>
                    <tr>
                        <th rowspan="2" scope="col">地形</th>
                        @foreach ($groups as $key => $label)
                            <th colspan="{{ $key === 0 ? 1 : 3 }}" scope="colgroup" data-group="{{ $key }}">{{ $label }}</th>
                        @endforeach
                    </tr>
                    <tr>
                        @foreach ($terrains[0]['slots'] as $slot)
                            <th scope="col" data-group="{{ $slot['specialty'] ?? 0 }}" data-grade="{{ $slot['rarity'] }}">{{ $grades[$slot['rarity']] }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                @foreach ($terrains as $terrain)
                    <tr data-terrain="{{ $terrain['name'] }}" data-code="{{ $terrain['code'] }}">
                        <th scope="row">
                            {{-- CSSに渡す値はマスタの16進カラーだけに絞る。 --}}
                            <span class="hex" aria-hidden="true" style="background:{{ preg_match('/^#[0-9a-f]{6}$/iD', $terrain['color'] ?? '') ? $terrain['color'] : '#8f9d91' }}"></span>
                            {{ $terrain['name'] }}
                        </th>
                        @foreach ($terrain['slots'] as $slot)
                            @php
                                $item = $slot['item'];
                                $group = $slot['specialty'] ?? 0;
                                $label = $groups[$group].'・'.$grades[$slot['rarity']];
                            @endphp
                            <td data-group="{{ $group }}" data-grade="{{ $slot['rarity'] }}" data-label="{{ $label }}"
                                data-name="{{ $item['name'] ?? '' }}" data-code="{{ $item['code'] ?? '' }}"
                                data-id="{{ $item['id'] ?? '' }}" data-weight="{{ $item['unit_weight'] ?? '' }}"
                                data-description="{{ $item['description'] ?? '' }}">
                                <button type="button" class="slot" aria-haspopup="dialog">
                                    <span class="mobile-label">{{ $label }}</span>
                                    @if ($item && $item['image_url'])
                                        {{-- 既存のコードに新しい素材画像を配置したので、持ち物画面と同じ版を読み込む。 --}}
                                        <img src="{{ $item['image_url'] }}?v=materials5" loading="lazy" width="44" height="44" alt="">
                                    @elseif ($item)
                                        <span class="placeholder">画像なし</span>
                                    @endif
                                    <span class="name">{{ $item['name'] ?? '未設定' }}</span>
                                    <span class="idea" hidden></span>
                                    <span class="duplicate" hidden>品名が重複</span>
                                </button>
                            </td>
                        @endforeach
                    </tr>
                @endforeach
                </tbody>
            </table>
            <p class="empty" id="no-results" hidden>条件に合う枠がありません。検索条件を変えてください。</p>
        </div>
    @endif
</main>
{{-- メモだけを扱う。送信先を持たず、ゲームの品目・所持数や抽選設定を変更しない。 --}}
<dialog id="detail" aria-labelledby="item-name">
    <form method="dialog">
        <p id="slot-label"></p>
        <div class="item">
            <div id="art"></div>
            <div><h2 id="item-name"></h2><p id="item-info"></p></div>
        </div>
        <p id="description"></p>
        <label for="replacement">差し替え案</label>
        <input type="text" id="replacement" maxlength="100" placeholder="空欄で候補に追加すると「未定」になります">
        <p class="hint">メモはこのブラウザにだけ保存します。ゲームの設定は変わりません。</p>
        <div class="actions">
            <button type="button" id="remove" hidden>候補から外す</button>
            <button type="button" data-close>閉じる</button>
            <button class="primary" id="save">候補に追加</button>
        </div>
    </form>
</dialog>
<dialog id="proposals" aria-labelledby="list-title">
    <h2 id="list-title">差し替え候補</h2>
    <p id="review-conflicts" hidden></p>
    <p class="hint">絞り込みにかかわらず、記録した候補をすべて表示します。</p>
    <textarea id="list" readonly rows="10" aria-label="地形、系統、レア度、現在の品名と差し替え案"></textarea>
    <p id="copy-result" role="status"></p>
    <div class="actions">
        <button type="button" data-close>閉じる</button>
        <button type="button" class="primary" id="copy">一覧をコピー</button>
    </div>
</dialog>
</body>
</html>

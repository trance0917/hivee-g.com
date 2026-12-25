{{-- 過去の出現内容は変更せず、新しい開催の初期値としてのみコピーする。 --}}
<form id="boss-form" method="post" action="{{ route('settings.bosses.store') }}">
    @csrf
    <div class="setup">
        {{-- 旧開催と同じコードで妖怪の立ち絵を更新する。 --}}
        <img alt="" src="{{ $assetPaths[$boss['code']] }}.webp">
        <label>ボス
            <select name="code" required>
                @foreach($all as $code => $row)
                    <option value="{{ $code }}" @selected($boss['code'] === $code)>{{ $row[0] }}（{{ $row[1] }}）</option>
                @endforeach
            </select>
        </label>
        <label>テンプレートを呼び出す
            <select id="presets">
                @if($copy)<option selected value="copy" disabled>開催 #{{ $copy }} の複製（未登録）</option>@endif
                <option value="">標準設定</option>
                @foreach($templates as $template)
                    <option value="{{ $template->id }}" @selected($selected === (int) $template->id)>{{ $template->name }}</option>
                @endforeach
            </select>
        </label>
    </div>
    <fieldset>
        <legend>出現を予約する（日本時間）</legend>
        <div class="fields">
            {{-- 地図で確定したマスだけを送信。表示用の村名や地形は登録条件に使わない。 --}}
            <div class="location">
                <span id="cell-label">出現マス</span>
                <input type="hidden" name="hex" value="{{ $cell->hex_id ?? '' }}">
                <button type="button" id="pick-cell" aria-haspopup="dialog" aria-labelledby="cell-label cell-name"
                    data-center="{{ json_encode($center) }}" data-cell="{{ json_encode($cell) }}">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" aria-hidden="true">
                        <path d="M3 5l6-2 6 2 6-2v16l-6 2-6-2-6 2zM9 3v16M15 5v16"/>
                    </svg>
                    <span id="cell-name">{{ $cell ? ($cell->name ? $cell->name.'（'.$cell->terrain_name.'）' : $cell->terrain_name) : '地図から選択' }}</span>
                </button>
                <small id="cell-id" @if(!$cell) hidden @endif>{{ $cell->hex_id ?? '' }}</small>
            </div>
            <label>出現開始<input required type="datetime-local" name="start" value="{{ $values['start'] ?? '' }}"></label>
            <label>終了日<input required type="date" name="day" value="{{ $values['day'] ?? '' }}"></label>
            <label>終了時刻
                <select required name="hour">
                    <option value="">選択</option>
                    @foreach(range(0, 23) as $h)
                        <option value="{{ $h }}" @selected((string)($values['hour'] ?? '') === (string)$h)>{{ $h }}時</option>
                    @endforeach
                </select>
            </label>
            <label>戦闘間隔
                <select name="period">
                    @foreach([15, 30, 60] as $p)
                        <option value="{{ $p }}" @selected($values['period'] == $p)>{{ $p }}分ごと</option>
                    @endforeach
                </select>
            </label>
            <label>出現予告
                <select name="lead">
                    @foreach($leads as $h)
                        <option value="{{ $h }}" @selected($values['lead'] == $h)>{{ !$h ? '予告なし' : ($h < 24 ? $h.'時間前' : ($h / 24).'日前') }}</option>
                    @endforeach
                </select>
            </label>
        </div>
        <small>初戦は出現から1間隔後。終了と同時刻の戦闘を含みます。</small>
    </fieldset>
    <fieldset>
        <legend>強さと経験値</legend>
        <div class="fields strength">
            @foreach(['hp'=>'最大HP','counter'=>'基礎反撃','scale'=>'反撃倍率 %','hunt'=>'狩猟から受ける倍率 %','gather'=>'採集から受ける倍率 %','exp'=>'1撃のEXP'] as $key => $label)
                <label>{{ $label }}<input required type="number" min="1" name="{{ $key }}" value="{{ $values[$key] }}"></label>
            @endforeach
        </div>
    </fieldset>
    {{-- 参加と貢献は同じ品目を異なる割合で抽選する。討伐の品目と行数は独立。 --}}
    @php
        $grades = ['normal'=>'ノーマル', 'rare'=>'レア', 'super_rare'=>'スーパーレア', 'epic'=>'エピック'];
        // 収穫品の画像が未制作でも、登録済みの行と追加候補の両方で品名と等級は表示する。
        $dropItems = $items->map(function ($item) {
            $path = 'assets/images/items/'.rawurlencode($item->category).'/'.rawurlencode($item->code).'.webp';
            return (object) [...(array) $item, 'image' => is_file(public_path($path)) ? '/'.$path : null];
        });
    @endphp
    <script type="application/json" id="drop-items">@json($dropItems->values())</script>
    @foreach(['参加貢献ドロップ', '討伐ドロップ'] as $group => $title)
        @php($columns = $group === 0 ? [0=>'参加', 1=>'貢献'] : [2=>'討伐'])
        <fieldset data-drops="{{ $group }}">
            <legend>{{ $title }}</legend>
            <small>{{ $group === 0 ? '参加・貢献で品目は共通です。' : '討伐成功時、貢献率1%以上のユーザーに1個付与します。' }}各列の合計を100%にしてください（0.1%単位）。</small>
            <details class="drop-picker">
                <summary>＋ 品目を追加</summary>
                <div class="drop-search">
                    <input type="search" aria-label="{{ $title }}の品目を検索" placeholder="品目名・コードで検索">
                    <select aria-label="{{ $title }}の等級">
                        <option value="">すべての等級</option>
                        @foreach($grades as $grade => $text)
                            <option value="{{ $grade }}">{{ $text }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="drop-options"></div>
                <small role="status"></small>
            </details>
            <table class="rates" aria-label="{{ $title }}">
                <thead><tr><th>品目名</th>@foreach($columns as $pool)<th>{{ $pool }} %</th>@endforeach<th>操作</th></tr></thead>
                <tbody>
                @foreach($values['drop_ids'][$group] as $i => $id)
                    @php($item = $dropItems->get($id))
                    <tr>
                        {{-- 素材名はマスタの表示専用。品目が消えても割合が次の行にずれないよう残す。 --}}
                        <th scope="row">
                            <input type="hidden" name="drop_ids[{{ $group }}][]" value="{{ $id }}">
                            <div class="portrait">
                                <img alt="" @if($item?->image) src="{{ $item->image }}" @else hidden @endif>
                                <div><span>{{ $item?->name ?? '削除済みの品目' }}</span><small>{{ $item ? $grades[$item->rarity] : '外してください' }}</small></div>
                            </div>
                        </th>
                        {{-- 抽選と同じく0.1%刻み。整数で登録済みの開催もそのまま複製できる。 --}}
                        @foreach($columns as $p => $pool)
                            <td>
                                <input required type="number" min="0" max="100" step="0.1" inputmode="decimal"
                                    name="rates[{{ $p }}][{{ $i }}]" value="{{ $values['rates'][$p][$i] }}"
                                    data-pool="{{ $p }}" data-label="{{ $pool }}" aria-label="{{ $item?->name }} {{ $pool }} %">
                            </td>
                        @endforeach
                        <td><button type="button" data-remove aria-label="{{ $item?->name }}を外す">外す</button></td>
                    </tr>
                @endforeach
                </tbody>
                <tfoot><tr><th>合計</th>@foreach($columns as $p => $pool)<td><output data-total="{{ $p }}"></output></td>@endforeach<td></td></tr></tfoot>
            </table>
            <small data-empty hidden>「＋ 品目を追加」から1品以上選んでください。</small>
        </fieldset>
    @endforeach
</form>

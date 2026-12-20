{{-- 過去の出現内容は変更せず、新しい開催の初期値としてのみコピーする。 --}}
<form id="boss-form" method="post" action="{{ route('settings.bosses.store') }}">
    @csrf
    <div class="setup">
        <img alt="" src="/assets/images/bosses/{{ $boss['code'] }}.webp">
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
    <fieldset>
        <legend>素材と提供割合</legend>
        <small>0.1%単位で入力し、各列の合計を100%にしてください。</small>
        <table class="rates">
            <thead><tr><th>素材名</th><th>参加 %</th><th>貢献 %</th><th>確定 %</th></tr></thead>
            <tbody>
            @foreach($boss['loot'] as $i => $loot)
                <tr>
                    {{-- 素材名はマスタの表示専用。開催ごとに送信するのは各枠の提供割合だけ。 --}}
                    <th scope="row">
                        <div class="portrait">
                            <img alt="" src="/assets/images/items/other/{{ $loot['code'] }}.webp">
                            <div>{{ $loot['name'] }}<small>{{ ['ノーマル','レア','スーパーレア','エピック'][$i%4] }}</small></div>
                        </div>
                    </th>
                    {{-- 抽選と同じく0.1%刻み。整数で登録済みの開催もそのまま複製できる。 --}}
                    @foreach(['参加','貢献','確定'] as $p => $pool)
                        <td>
                            @if(($p === 2) === ($i >= 4))
                                <input required type="number" min="0" max="100" step="0.1" inputmode="decimal"
                                    name="rates[{{ $p }}][{{ $i%4 }}]" value="{{ $values['rates'][$p][$i%4] }}"
                                    data-pool="{{ $p }}" aria-label="{{ $loot['name'] }} {{ $pool }} %">
                            @else
                                <span aria-hidden="true">—</span>
                            @endif
                        </td>
                    @endforeach
                </tr>
            @endforeach
            </tbody>
            <tfoot><tr><th>合計</th>@foreach([0,1,2] as $p)<td><output data-total="{{ $p }}"></output></td>@endforeach</tr></tfoot>
        </table>
    </fieldset>
</form>

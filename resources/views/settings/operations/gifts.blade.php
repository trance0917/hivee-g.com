@extends('settings.operations.layout',['title'=>'プレゼント管理'])
@push('assets')
@viteReactRefresh
@vite('resources/js/settings/gifts.tsx')
@endpush
@section('content')
{{-- 予約を含む一覧はサーバーで絞り込み、追加画面だけをブラウザ内で編集する。 --}}
<div class="row" style="justify-content:space-between">
    <nav class="row" aria-label="配布状況">
        @foreach([''=>'すべて','active'=>'予約・繰り返し中','done'=>'配布済み','stopped'=>'停止済み'] as $value=>$label)
            <a href="{{ route('settings.gifts', $value ? ['state'=>$value] : []) }}" @if((string)request('state')===$value) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
    <div id="gift-editor" data-props="{{ json_encode($props, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE) }}"></div>
</div>
<section>
    <div class="row"><h2>配布一覧　{{ number_format($rows->total()) }}件</h2><small>日時はすべて日本時間</small></div>
    <div class="scroll"><table>
        <thead><tr><th>タイトル・宛先</th><th>1人分の内容</th><th>配布予定・受取期限</th><th>状態</th></tr></thead>
        <tbody>
        @forelse($rows as $row)
            <tr>
                <td><strong>{{ $row->title }}</strong>
                    <small>{{ $row->user_id ? $row->recipient.'（#'.$row->user_id.'）' : '配布時点の全ユーザー' }}</small>
                    @if($row->message)<details><summary>メッセージ</summary><small style="white-space:pre-wrap">{{ $row->message }}</small></details>@endif
                </td>
                <td>
                    @if($row->coins)<strong>無償コイン {{ number_format($row->coins) }}枚</strong>@endif
                    @foreach($lines->get($row->id, []) as $line)<div>{{ $line->name }} ×{{ $line->quantity }}</div>@endforeach
                </td>
                <td>
                    @php($first = \Carbon\CarbonImmutable::parse($row->starts_at ?? $row->created_at))
                    {{ $row->mode === 'weekly' ? '毎週'.$first->locale('ja')->isoFormat('ddd').'曜 '.$first->format('H:i') : ($row->mode === 'now' ? '即時' : '日時指定') }}
                    <small>{{ $row->mode === 'weekly' ? '初回 ' : '' }}{{ $first->format('Y/m/d H:i') }}{{ $row->last_on ? ' 〜 '.$row->last_on : '' }}</small>
                    @if($row->next_at)<strong>次回 {{ substr($row->next_at,0,16) }}</strong>@endif
                    <small>受取期限　{{ !$row->claim_minutes ? '無期限' : ($row->mode === 'weekly' ? '各回の配布から'.$first->locale('ja')->diffForHumans($first->addMinutes($row->claim_minutes), ['syntax'=>\Carbon\CarbonInterface::DIFF_ABSOLUTE,'parts'=>5]) : $first->startOfMinute()->addMinutes($row->claim_minutes)->format('Y/m/d H:i')) }}</small>
                </td>
                <td>{{ $row->stopped_at ? '停止済み' : ($row->next_at ? ($row->issued ? '繰り返し中' : '予約中') : '配布済み') }}
                    <small>配布 {{ $row->issued }}回</small>
                    @if($row->next_at)
                        <form method="post" action="{{ route('settings.gifts.stop',$row->id) }}" onsubmit="return confirm('今後の配布を停止しますか？ 配布済みのプレゼントは残ります。')">
                            @csrf<button type="submit">配布を停止</button>
                        </form>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="4">該当するプレゼントはありません。</td></tr>
        @endforelse
        </tbody>
    </table></div>
    {{ $rows->links() }}
</section>
@endsection

@extends('settings.operations.layout',['title'=>$onlyPurchases ? 'コイン購入履歴' : 'コイン取引履歴'])
@section('content')
{{-- 本番・テスト・模擬を区別し、未入金の注文に増減を表示しない。 --}}
@php($states=['completed'=>'完了','pending'=>'確認待ち','cancelled'=>'取消','failed'=>'失敗'])
<section><form method="get" class="row">
<label>取引番号・Stripe ID・公開ID・名前<input class="wide" name="q" type="search" maxlength="255" value="{{ request('q') }}"></label>
<label>ユーザーID<input class="wide" type="number" min="1" name="user" value="{{ request('user') }}"></label>
<label>状態<select class="wide" name="status"><option value="">すべて</option>@foreach($states as $k=>$label)<option value="{{ $k }}" @selected(request('status')===$k)>{{ $label }}</option>@endforeach</select></label>
<button type="submit">絞り込む</button><a href="{{ url()->current() }}">クリア</a></form></section>
<section><p>{{ number_format($rows->total()) }}件　確定日時の新しい順（日本時間）</p>
<div class="scroll"><table><thead><tr><th>確定日時・状態</th><th>ユーザー</th><th>商品・取引番号</th><th>決済</th><th>増減 / 残高</th></tr></thead><tbody>
@forelse($rows as $o)<tr>
<td style="min-width:145px">{{ $o->completed_at ?? '未確定' }}<small>{{ $states[$o->status] ?? $o->status }}　受付 {{ $o->created_at }}</small></td>
<td style="min-width:130px">@if($o->user_id)<a href="{{ route('settings.player',$o->user_id) }}">{{ $o->name ?: '名前未設定' }}</a><small>#{{ $o->user_id }} {{ '@'.$o->text_id }} {{ $o->deleted_at ? '退会済み' : '' }}</small>@else 削除済み @endif</td>
{{-- 単価は注文当時の記録。まとめ買いの商品名には既にセットの個数が含まれる。 --}}
<td style="min-width:230px">{{ $o->product_name }}
@if($o->unit_coins)
<small>{{ $o->kind === 'bulk' ? '通常単価' : '単価' }} {{ number_format($o->unit_coins) }} コイン　数量 {{ $o->quantity }}</small>
@endif
<small>{{ $o->reference }}</small><small>{{ $o->payment_intent }} {{ $o->provider_reference }}</small></td>
{{-- 配布の無償コインは売上・購入分と区別する。 --}}
<td style="min-width:100px">{{ $o->amount_jpy ? number_format($o->amount_jpy).'円' : '—' }}<small>{{ $o->kind === 'gift' ? '運営配布' : ($o->provider==='stripe' ? ($o->stripe_live ? 'Stripe 本番' : 'Stripe テスト') : $o->provider) }}</small></td>
<td style="min-width:145px">@if($o->delta === null) — @else
{{ sprintf('%+d',$o->delta) }}
<small>残高 {{ number_format($o->balance_after - $o->delta) }} → {{ number_format($o->balance_after) }}</small>
<small>うち有料 {{ number_format($o->paid_balance_after) }}</small>
@endif</td></tr>
@empty<tr><td colspan="5">該当する取引はありません。</td></tr>@endforelse
</tbody></table></div>{{ $rows->links() }}</section>
@endsection

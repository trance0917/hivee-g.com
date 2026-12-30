@extends('settings.operations.layout',['title'=>'売上管理'])
@section('content')
{{-- 決済総額と実入金額を混同しない。 --}}
<form method="get" class="row"><label>対象月 <input type="month" name="month" value="{{ $month }}" required></label><button type="submit">表示</button></form>
<section><h2>{{ $month }}　{{ number_format($total->yen ?? 0) }}円</h2><p>{{ $total->sales }}件・購入者 {{ $total->buyers }}人</p>
<small>本番Stripeで確定したコイン購入額。手数料・返金・チャージバック控除前です。日本時間で集計します。</small></section>
<section class="scroll"><table><thead><tr><th>日付</th><th>購入件数</th><th>購入者数</th><th>決済総額</th></tr></thead><tbody>
@forelse($rows as $r)<tr><td>{{ $r->day }}</td><td>{{ $r->sales }}</td><td>{{ $r->buyers }}</td><td>{{ number_format($r->yen) }}円</td></tr>
@empty<tr><td colspan="4">対象月の購入はありません。</td></tr>@endforelse</tbody></table></section>
@endsection

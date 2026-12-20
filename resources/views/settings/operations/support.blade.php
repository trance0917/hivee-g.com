@extends('settings.operations.layout',['title'=>'お問い合わせ'])
@section('content')
{{-- 送信者が記入した取引番号は調査の手掛かりに限る。 --}}
@php($states=['open'=>'未対応','working'=>'対応中','closed'=>'対応済み'])
<div class="row"><a href="{{ route('settings.support') }}">すべて</a>@foreach($states as $k=>$label)<a href="?status={{ $k }}">{{ $label }}</a>@endforeach</div>
@forelse($rows as $r)<article><h2>#{{ $r->id }}　{{ $categories[$r->category] }}　{{ $states[$r->status] }}</h2>
<small>{{ $r->created_at }}　{{ $r->email }}</small>
@if($r->user_id)<a href="{{ route('settings.player',$r->user_id) }}">送信時のユーザー #{{ $r->user_id }}</a>@endif
@if($r->reference)<p><a href="{{ route('settings.ledger',['q'=>$r->reference]) }}">取引を調べる　{{ $r->reference }}</a></p>@endif
<p style="white-space:pre-wrap;margin:16px 0">{{ $r->body }}</p>
<form method="post" action="{{ route('settings.respond',$r->id) }}" class="row">@csrf @method('PATCH')
<select name="status" aria-label="対応状況">@foreach($states as $k=>$label)<option value="{{ $k }}" @selected($r->status===$k)>{{ $label }}</option>@endforeach</select>
<button type="submit">状態を保存</button><small>返信は別途メールで行ってください。</small></form></article>
@empty<section>該当するお問い合わせはありません。</section>@endforelse{{ $rows->links() }}
@endsection

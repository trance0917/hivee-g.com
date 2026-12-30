@extends('settings.operations.layout',['title'=>'運営ダッシュボード'])
@section('content')
{{-- 全体の状況から個別調査へ直接進む。 --}}
<p>{{ now()->format('Y/m/d H:i') }} 時点（日本時間）</p>
<div class="cards">@foreach($metrics as $title=>$value)<article>{{ $title }}<strong>{{ $value }}</strong></article>@endforeach</div>
<section><h2>確認が必要なもの</h2><div class="row">
<a href="{{ route('settings.support',['status'=>'open']) }}">未対応のお問い合わせ</a>
<a href="{{ route('settings.purchases',['status'=>'pending']) }}">支払い確認待ち</a>
<a href="{{ route('settings.users.index') }}">ユーザーを調べる</a>
<a href="{{ route('settings.bosses') }}">ボスの開催状況</a></div></section>
@endsection

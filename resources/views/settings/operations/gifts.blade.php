@extends('settings.operations.layout',['title'=>'アイテム配布'])
@section('content')
{{-- 選択ミスで全員配布しないよう確認欄を独立させる。 --}}
<section><form method="post" action="{{ route('settings.distribute') }}">@csrf
<input type="hidden" name="reference" value="{{ old('reference', (string)Illuminate\Support\Str::uuid()) }}">
<label>贈り物の名前<input class="wide" name="title" maxlength="80" value="{{ old('title') }}" required></label>
<div class="row"><label>対象 <select name="audience"><option value="one">個人</option><option value="all">現在の全ユーザー</option></select></label>
<label>個人の内部ID <input type="number" min="1" name="user_id" value="{{ old('user_id',request('user')) }}"></label></div>
@include('settings.operations.item',['max'=>999])
<label><input type="checkbox" name="confirm_all" value="1"> 全員配布の場合のみチェック</label>
<p>プレイヤーはガイドの「デイリーと贈り物」で1回だけ受け取れます。</p><button type="submit">配布する</button></form></section>
@foreach($rows as $gift)<article>{{ $gift->title }}　{{ $gift->name }} ×{{ $gift->quantity }}<small>{{ $gift->created_at }}　{{ $gift->user_id ? '個人 #'.$gift->user_id : '全員（#'.$gift->last_user_id.' まで）' }}</small></article>@endforeach{{ $rows->links() }}
@endsection

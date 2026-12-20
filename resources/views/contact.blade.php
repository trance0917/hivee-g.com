@extends('player-layout',['title'=>'お問い合わせ'])
@section('content')
{{-- 受付番号は送信元のセッションにのみ表示する。 --}}
@if(session('ticket')) <p role="status">お問い合わせを受け付けました。受付番号は #{{ session('ticket') }} です。</p>@endif
<form method="post" action="/contact">@csrf
<label>種類<select name="category">@foreach($categories as $key=>$label)<option value="{{ $key }}" @selected(old('category')===$key)>{{ $label }}</option>@endforeach</select></label>
<label>返信先メールアドレス<input type="email" name="email" value="{{ old('email') }}" autocomplete="email" required maxlength="254"></label>
<label>取引番号（購入のお問い合わせの場合）<input name="reference" value="{{ old('reference') }}" maxlength="100"></label>
<label>内容<textarea rows="6" name="body" required maxlength="3000">{{ old('body') }}</textarea></label>
<p>カード番号・パスワード・確認コードは書かないでください。入力情報はお問い合わせ対応に使用します。</p>
<button>送信する</button></form>
@endsection

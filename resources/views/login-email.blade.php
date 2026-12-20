@extends('player-layout',['title'=>'メールでログイン'])
@section('content')
{{-- 確認コードを送信したブラウザのみでパスワードを設定する。 --}}
@if(request('step') === 'verify' && session()->has('email_setup'))
<p>{{ session('email_setup.email') }} に送った確認コードを入力し、新しいパスワードを設定してください。コードは10分間有効です。</p>
<form action="/login/email/verify" method="post">@csrf
<label>確認コード<input name="code" inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code" required></label>
<label>新しいパスワード<input type="password" minlength="12" maxlength="72" name="password" autocomplete="new-password" required></label>
<small>12文字以上、72バイト以内で設定してください。</small>
<label>もう一度入力<input type="password" name="password_confirmation" autocomplete="new-password" required></label>
<button>パスワードを設定してログイン</button></form>
<p><a href="/login/email?step=send">確認メールを送り直す</a></p>
@else
<form action="/login/email" method="post">@csrf
<label>メールアドレス<input type="email" name="email" autocomplete="username" maxlength="254" required></label>
<label>パスワード<input type="password" name="password" autocomplete="current-password" required></label>
<button>ログイン</button></form>
<details @if(request('step') === 'send') open @endif><summary>新規登録・パスワードを忘れた方</summary>
<p>確認メールをお送りします。SNSで登録済みのアドレスなら、同じアカウントにパスワードを設定できます。</p>
<form action="/login/email/send" method="post">@csrf
<label>メールアドレス<input type="email" name="email" autocomplete="email" maxlength="254" required></label>
<button>確認コードを送る</button></form></details>
@endif
<small>ご利用前に利用規約とプライバシーポリシーをご確認ください。</small>
@endsection

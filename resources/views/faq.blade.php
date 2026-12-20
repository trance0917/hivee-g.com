@extends('player-layout',['title'=>'よくある質問'])
@section('content')
{{-- プレイ開始前にも確認できるように公開する。 --}}
<details open><summary>最初は何をすればいい？</summary><p>妖精を選んで村に入り、近くのマスに収穫へ送りましょう。地図右上の「？」から初回報酬やデイリーの達成状況を確認できます。</p></details>
<details><summary>集めた素材はどこにある？</summary><p>所属村に帰着すると倉庫に届きます。ほかの村に駐屯している場合は、妖精のバッグを開いて確認してください。</p></details>
<details><summary>同じメールアドレスでSNSと併用できる？</summary><p>はい。<a href="/login/email?step=send">メールの確認</a>から、既存アカウントと同じ確認済みアドレスでパスワードを設定できます。退会後は新しいアカウントになります。</p></details>
<details><summary>購入したコインが反映されない</summary><p>再購入する前にショップの購入履歴を確認し、取引番号と日時を添えて<a href="/contact">お問い合わせ</a>ください。カード番号は不要です。</p></details>
<details><summary>購入コインはいつまで使える？</summary><p>付与から1年後の同時刻までです。2月29日に付与された分は翌年2月28日の同時刻に失効します。ショップで期限を確認できます。</p></details>
<details><summary>隠し宝箱はどうやって見つける？</summary><p>妖精の遠征でも現地収穫でも、箱のあるマスを最初に収穫すると中身が手に入ります。発見されると、宝箱は別の場所へ移ります。</p></details>
@endsection

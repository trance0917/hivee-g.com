@extends('legal.layout', ['page' => 'tokushoho'])

@section('content')
    <p>Hivee（ハイビー）のショップで販売するゲーム内通貨「コイン」の購入条件をご案内します。</p>
    <div class="contents">
        <a href="#seller">販売者・お問い合わせ</a>
        <a href="#prices">コインの価格</a>
        <a href="#payment">お支払いと付与</a>
        <a href="#refunds">キャンセル・返金</a>
    </div>

    <h2 id="seller">販売者・お問い合わせ</h2>
    @include('legal.contact', ['role' => '販売業者・運営責任者'])

    <h2 id="prices">コインの価格</h2>
    <p>価格は1プランあたりの税込総額です。受取合計にはボーナス分を含みます。</p>
    {{-- ショップの購入候補と同じ計算結果を使用し、ボーナスの端数処理も一致させる。 --}}
    <table aria-label="プラン別のコイン数と税込価格">
        <thead>
        <tr><th scope="col">基本</th><th scope="col">ボーナス</th><th scope="col">受取合計</th><th scope="col">税込価格</th></tr>
        </thead>
        <tbody>
        @foreach ($packs as $pack)
            <tr>
                <td>{{ number_format($pack['base_coins']) }}</td>
                <td>{{ number_format($pack['bonus_coins']) }}</td>
                <td>{{ number_format($pack['base_coins'] + $pack['bonus_coins']) }}</td>
                <td>{{ number_format($pack['amount_jpy']) }}円</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <h2 id="payment">お支払いと付与</h2>
    <dl>
        <dt>商品と利用範囲</dt>
        <dd>購入したアカウントで、Hiveeのショップ内の商品や妖精の追加、ガチャに利用できるコインです。残高と取引履歴はショップで確認できます。</dd>
        <dt>商品代金以外の費用</dt>
        <dd>送料・販売手数料はかかりません。インターネット接続料や通信料はお客様のご負担です。</dd>
        <dt>お支払い方法・時期</dt>
        <dd>Stripeを通じたクレジットカード決済です。購入確定時に毎回一括で決済し、自動更新はありません。口座からの引き落とし日はカード会社との契約によります。</dd>
        <dt>引渡時期・方法</dt>
        <dd>お支払いの完了を確認後、直ちに購入したアカウントのコイン残高に反映します。</dd>
        <dt>コインの有効期限</dt>
        <dd>@include('legal.coin-validity')</dd>
        <dt>申込期間・販売条件</dt>
        <dd>通常のプランに申込期限はありません。販売期間や購入数に制限がある場合は、対象商品の購入画面に表示します。未成年の方は購入前に保護者など法定代理人の同意を得てください。</dd>
        <dt>利用環境</dt>
        <dd>インターネット接続と、JavaScript・Cookie・WebGLに対応するPCまたはスマートフォンのブラウザが必要です。ご購入前に、お使いの端末でワールドとショップが動作することをご確認ください。</dd>
    </dl>

    <h2 id="refunds">キャンセル・返品・交換・返金</h2>
    <p><strong>お客様のご都合による場合</strong><br>
        購入確定後すぐに提供するデジタル商品のため、プランの選び間違いを含め、原則としてキャンセル、返品、交換、返金をお受けできません。購入を確定する前に、アカウント、受取合計、税込価格をご確認ください。</p>
    <p><strong>コインが届かない、数量が違う、二重に決済された場合</strong><br>
        再購入せずに「コイン購入履歴」を確認し、公開ID、購入日時、金額、分かれば取引番号を<a href="#seller">上記の窓口</a>へお知らせください。調査のうえ、不足分の付与、重複分の返金など状況に応じて対応します。カード番号やセキュリティコードは送らないでください。</p>
    <p>法令により取消し、解除、返金、払戻しなどが認められる場合は、その定めに従います。</p>
@endsection

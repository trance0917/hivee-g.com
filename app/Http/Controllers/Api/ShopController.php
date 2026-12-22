<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Character;
use App\Models\ShopOrder;
use App\Services\ShopCatalog;
use App\Services\ShopCheckout;
use App\Services\StripeCheckout;
use App\Services\ShopBundles;
use App\Services\ShopFairies;
use App\Services\ShopGachas;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ShopController extends Controller
{
    public function index(Request $request, ShopCatalog $catalog, ShopFairies $fairies, ShopBundles $bundles, ShopGachas $gachas)
    {
        return response()->json(\App\Services\ShopWallet::overview($request->user()->id) + ['gachas' => $gachas->offers(), 'products' => $catalog->productsFor($request->user()->id)->values(),
            'fairy_offer' => $fairies->offer($request->user()),
            'bundles' => $bundles->offers($request->user()->id),
            'packs' => $catalog->packs()->values(), 'mock_payments' => StripeCheckout::mock(),
            'stripe_payments' => StripeCheckout::enabled()]);
    }

    public function store(Request $request, ShopCheckout $checkout)
    {
        $intent = $request->validate(['reference' => ['required', 'uuid'], 'kind' => ['required', Rule::in(['topup', 'item', 'bulk', 'fairy', 'bundle', 'gacha'])],
            // 表示時の見積もりが変化していれば、決済を開始する前に選び直す。
            'amount_jpy' => ['sometimes', 'integer', 'min:1'], 'bonus_coins' => ['sometimes', 'integer', 'min:0'],
            'code' => ['required', 'string', 'max:100'], 'quantity' => ['required', 'integer', 'between:1,2147483647'],
            'unit_coins' => ['required_if:kind,item,bulk,fairy,bundle,gacha', 'integer', 'min:1'],
            'quote' => ['required_if:kind,bundle,gacha', 'string', 'size:64']]);
        $intent['quantity'] = (int) $intent['quantity'];
        if (isset($intent['unit_coins'])) {
            $intent['unit_coins'] = (int) $intent['unit_coins'];
        }

        return $this->receipt($checkout->purchase($request->user()->id, $intent));
    }

    public function show(Request $request, string $reference)
    {
        return $this->receipt(ShopOrder::with('entry')->where('user_id', $request->user()->id)->where('reference', $reference)->firstOrFail());
    }

    public function verify(Request $request, string $reference, StripeCheckout $stripe)
    {
        // セッション番号や金額をクライアントから受け取らず、本人のコイン注文だけを照合する。
        $order = ShopOrder::with('entry')->where('user_id', $request->user()->id)->where('reference', $reference)
            ->where('kind', 'topup')->where('provider', 'stripe')->firstOrFail();

        return $this->receipt($stripe->verify($order));
    }

    private function receipt(ShopOrder $order)
    {
        // 再送・明細からの復帰でも、すでに選択を終えた枠をもう一度開かない。
        if ($order->kind === 'fairy') {
            $order->setAttribute('pending_character', Character::where('user_id', $order->user_id)
                ->whereNull('specialty')->orderBy('slot')->first(['id', 'slot'])?->only('id', 'slot'));
        }

        return response()->json($order);
    }

    public function history(Request $request)
    {
        $params = $request->validate(['kind' => ['required', Rule::in(['topup', 'item'])], 'page' => ['sometimes', 'integer', 'min:1']]);

        return ShopOrder::with('entry')->where('user_id', $request->user()->id)
            ->whereIn('kind', $params['kind'] === 'item' ? ['item', 'bulk', 'fairy', 'bundle', 'gacha', 'expiry'] : ['topup'])
            ->latest('id')->simplePaginate(20);
    }
}

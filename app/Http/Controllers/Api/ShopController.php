<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ShopOrder;
use App\Services\ShopCatalog;
use App\Services\ShopCheckout;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ShopController extends Controller
{
    public function index(Request $request, ShopCatalog $catalog, ShopCheckout $checkout)
    {
        return response()->json(['balance' => $checkout->balance($request->user()->id), 'products' => $catalog->products()->values(),
            'packs' => $catalog->packs()->values(), 'mock_payments' => (bool) config('shop.mock_payments')]);
    }

    public function store(Request $request, ShopCheckout $checkout)
    {
        $intent = $request->validate(['reference' => ['required', 'uuid'], 'kind' => ['required', Rule::in(['topup', 'item'])],
            'code' => ['required', 'string', 'max:100'], 'quantity' => ['required', 'integer', 'between:1,2147483647'],
            'unit_coins' => ['required_if:kind,item', 'integer', 'min:1']]);
        $intent['quantity'] = (int) $intent['quantity'];
        if (isset($intent['unit_coins'])) {
            $intent['unit_coins'] = (int) $intent['unit_coins'];
        }

        return response()->json($checkout->purchase($request->user()->id, $intent));
    }

    public function show(Request $request, string $reference)
    {
        return ShopOrder::with('entry')->where('user_id', $request->user()->id)->where('reference', $reference)->firstOrFail();
    }

    public function history(Request $request)
    {
        $params = $request->validate(['kind' => ['required', Rule::in(['topup', 'item'])], 'page' => ['sometimes', 'integer', 'min:1']]);

        return ShopOrder::with('entry')->where('user_id', $request->user()->id)->where('kind', $params['kind'])
            ->latest('id')->simplePaginate(20);
    }
}

<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Services\ShopCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ItemMasterController extends Controller
{
    private const PAGE_SIZES = [50, 100, 500];
    private const MAX_PRICE = 4294967295;

    public function index(Request $request, ShopCatalog $catalog): View
    {
        $filters = $request->validate([
            'category' => ['nullable', 'string', 'exists:item_categories,code'],
            'per_page' => ['sometimes', 'integer', Rule::in(self::PAGE_SIZES)],
        ]);
        $category = $filters['category'] ?? null;
        $perPage = (int) ($filters['per_page'] ?? self::PAGE_SIZES[0]);
        $items = Item::with('category')
            ->when($category !== null, fn ($query) => $query->whereHas('category', fn ($q) => $q->where('code', $category)))
            ->orderBy('id')->paginate($perPage)->appends($filters);
        $items->getCollection()
            ->filter(fn (Item $item) => $item->category->code === 'harvest')
            ->load('harvestSlots:id,item_id,terrain_code', 'harvestSlots.terrain:code,name');

        return view('settings.items', [
            'items' => $items,
            'prices' => $items->getCollection()->filter(fn (Item $item) => $catalog->acceptsProduct($item))->pluck('shop_price_coins', 'id'),
            'categories' => ItemCategory::orderBy('id')->get(),
            'category' => $category, 'pageSizes' => self::PAGE_SIZES, 'maxPrice' => self::MAX_PRICE,
        ]);
    }

    public function updateDiscardable(Request $request, Item $item): RedirectResponse
    {
        $input = $request->validate(['is_discardable' => ['required', 'boolean']]);
        abort_if($item->code === 'arca', 422, 'アルカは常に廃棄不可です。');
        $item->is_discardable = (bool) $input['is_discardable'];
        $item->save();

        return redirect()->route('settings.items.index', Arr::only($request->query(), ['category', 'per_page', 'page']))
            ->with('status', $item->name.'の廃棄設定を保存しました。');
    }

    public function updatePrice(Request $request, int $item, ShopCatalog $catalog): RedirectResponse
    {
        $range = 'between:1,'.self::MAX_PRICE;
        $input = $request->validate(['price' => ['required', 'integer', $range], 'expected_price' => ['present', 'nullable', 'integer', $range]], [
            'price.*' => '販売価格は1～4,294,967,295の整数で入力してください。',
            'expected_price.*' => '一覧を開き直して販売価格を確認してください。',
        ]);
        $name = DB::transaction(function () use ($item, $input, $catalog) {
            $product = Item::with('category')->lockForUpdate()->findOrFail($item);
            abort_unless($catalog->acceptsProduct($product), 404);
            $expected = $input['expected_price'] === null ? null : (int) $input['expected_price'];
            if ($product->shop_price_coins !== $expected) {
                throw ValidationException::withMessages(['price' => $product->name.'の価格は既に変更されています。現在の価格を確認してください。']);
            }
            $product->shop_price_coins = (int) $input['price'];
            $product->save();

            return $product->name;
        }, 3);

        return redirect()->route('settings.items.index', Arr::only($request->query(), ['category', 'per_page', 'page']))
            ->with('status', $name.'の販売価格を'.number_format((int) $input['price']).'コインに更新しました。');
    }
}

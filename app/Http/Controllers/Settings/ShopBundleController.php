<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\ShopBundle;
use App\Services\ShopBundles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ShopBundleController extends Controller
{
    public function index()
    {
        return view('settings.shop-bundles.index', ['bundles' => ShopBundle::orderBy('id')->paginate(50)]);
    }

    private function eligibleItems()
    {
        return Item::where('code', '<>', 'arca')->whereHas('category', fn ($q) => $q->whereIn('code', ShopBundles::CATEGORIES));
    }

    public function form(?ShopBundle $bundle = null)
    {
        $bundle ??= new ShopBundle();
        return view('settings.shop-bundles.form', ['bundle' => $bundle,
            'items' => $this->eligibleItems()->orderBy('name')->get(['id', 'name']),
            'lines' => $bundle->exists ? $bundle->items->map(fn ($i) => ['item_id' => $i->id, 'quantity' => $i->pivot->quantity])->all() : []]);
    }

    public function save(Request $request, ?ShopBundle $bundle = null)
    {
        $rules = [
            'name' => 'required|string|max:100', 'note' => 'nullable|string|max:255',
            'price' => 'required|integer|between:1,2147483647', 'is_active' => 'required|boolean',
            'purchase_limit' => 'nullable|integer|between:1,2147483647',
            'starts_on' => 'nullable|date_format:Y-m-d', 'ends_on' => ['nullable', 'date_format:Y-m-d'],
            'items' => 'required|array|min:1', 'items.*.item_id' => 'required|integer|min:1|distinct',
            'items.*.quantity' => 'required|integer|between:1,2147483647',
        ];
        if ($request->filled('starts_on')) {
            $rules['ends_on'][] = 'after_or_equal:starts_on';
        }
        if (!$bundle?->exists) {
            $rules['code'] = ['required', 'max:100', 'regex:/^[a-z0-9][a-z0-9_]*$/D', 'unique:shop_bundles,code'];
        }
        $data = $request->validate($rules);
        DB::transaction(function () use ($data, $bundle) {
            $record = $bundle?->exists ? ShopBundle::lockForUpdate()->findOrFail($bundle->id) : new ShopBundle();
            $lines = $data['items'];
            $ids = array_column($lines, 'item_id');
            if ($this->eligibleItems()->whereKey($ids)->count() !== count($ids)) {
                throw ValidationException::withMessages(['items' => '販売できる品目を選択してください。']);
            }
            $record->fill($data)->save();
            $contents = [];
            foreach (array_values($lines) as $position => $line) {
                $contents[$line['item_id']] = ['quantity' => $line['quantity'], 'position' => $position];
            }
            $record->items()->sync($contents);
        }, 3);
        return redirect()->route('settings.bundles.index')->with('status', 'セット商品を保存しました。');
    }
}

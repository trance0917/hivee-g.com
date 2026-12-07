<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\ShopGacha;
use App\Services\ShopBundles;
use App\Services\ShopGachas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ShopGachaController extends Controller
{
    public function index()
    {
        return view('settings.shop-gachas.index', ['gachas' => ShopGacha::orderBy('position')->orderBy('id')->paginate(50)]);
    }

    private function items()
    {
        return Item::where('code', '<>', 'arca')->whereHas('category', fn ($q) => $q->whereIn('code', ShopBundles::CATEGORIES));
    }

    public function form(?ShopGacha $gacha = null)
    {
        $gacha ??= new ShopGacha();
        $lines = $gacha->exists ? $gacha->prizes->map(fn ($p) => ['item_id' => $p->id,
            'percent' => $p->pivot->chance_bp / 100, 'position' => $p->pivot->position])->all() : [];
        return view('settings.shop-gachas.form', ['gacha' => $gacha, 'lines' => $lines, 'items' => $this->items()->orderBy('name')->get(['id', 'name'])]);
    }

    public function save(Request $request, ?ShopGacha $gacha = null)
    {
        $rules = ['name' => 'required|string|max:100', 'price' => 'nullable|required_if:is_active,1,true|integer|between:1,2147483647',
            'position' => 'required|integer|between:0,2147483647', 'is_active' => 'required|boolean',
            'starts_on' => 'nullable|date_format:Y-m-d', 'ends_on' => ['nullable', 'date_format:Y-m-d'],
            'prizes' => 'sometimes|array', 'prizes.*.item_id' => 'required|integer|distinct',
            'prizes.*.percent' => ['required', 'regex:/^\d{1,3}(?:\.\d{1,2})?$/D', 'numeric', 'between:0.01,100'],
            'prizes.*.position' => 'required|integer|between:0,2147483647'];
        if ($request->filled('starts_on')) {
            $rules['ends_on'][] = 'after_or_equal:starts_on';
        }
        $data = $request->validate($rules);
        $prizes = [];
        foreach ($data['prizes'] ?? [] as $line) {
            $prizes[$line['item_id']] = ['chance_bp' => (int) round($line['percent'] * 100), 'position' => $line['position']];
        }
        if ($request->boolean('is_active') && (!$data['price'] || array_sum(array_column($prizes, 'chance_bp')) !== ShopGachas::TOTAL)) {
            throw ValidationException::withMessages(['prizes' => '公開するには1回の価格と、合計100%の景品を設定してください。']);
        }
        DB::transaction(function () use ($data, $gacha, $prizes) {
            $record = $gacha ? ShopGacha::lockForUpdate()->findOrFail($gacha->id) : new ShopGacha();
            if ($this->items()->whereKey(array_keys($prizes))->count() !== count($prizes)) {
                throw ValidationException::withMessages(['prizes' => 'ショップの景品に設定できる品目を選んでください。']);
            }
            $record->fill($data)->save();
            $record->prizes()->sync($prizes);
        }, 3);
        return redirect()->route('settings.gachas.index')->with('status', 'ガチャを保存しました。');
    }
}

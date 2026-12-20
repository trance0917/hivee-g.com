<?php

namespace App\Http\Controllers\Settings;

use App\Models\User;
use App\Services\TreasureChests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class RewardsController
{
    // ユーザー倉庫の品目だけを配布対象とし、コイン台帳を操作しない。
    private function items()
    {
        return DB::table('items')->orderBy('name')->get(['id', 'name', 'code']);
    }

    public function gifts()
    {
        $rows = DB::table('operator_gifts as g')->join('items as i', 'i.id', '=', 'g.item_id')
            ->orderByDesc('g.id')->paginate(20, ['g.*', 'i.name']);

        return view('settings.operations.gifts', ['items' => $this->items(), 'rows' => $rows]);
    }

    public function distribute(Request $request)
    {
        $data = $request->validate(['title' => 'required|string|max:80', 'reference' => 'required|uuid', 'audience' => 'required|in:one,all',
            'user_id' => 'exclude_unless:audience,one|required|integer|min:1', 'confirm_all' => 'required_if:audience,all|accepted_if:audience,all',
            'item_id' => 'required|integer|exists:items,id', 'quantity' => 'required|integer|min:1|max:999']);
        $target = $data['user_id'] ?? null;
        if ($target && ! User::whereKey($target)->exists()) {
            throw ValidationException::withMessages(['user_id' => '対象ユーザーが見つかりません。']);
        }
        // 全員へ在庫を一斉に書き込まず、受取時に本人の倉庫へ反映する。
        DB::table('operator_gifts')->insertOrIgnore([
            'reference' => $data['reference'], 'title' => $data['title'], 'user_id' => $target, 'last_user_id' => User::max('id') ?? 0,
            'item_id' => $data['item_id'], 'quantity' => $data['quantity'], 'created_at' => now(),
        ]);

        return redirect()->route('settings.gifts')->with('message', 'ガイドから受け取れるようになりました。');
    }

    public function treasures(Request $request)
    {
        $editing = $request->integer('edit');
        $chest = $editing ? DB::table('treasure_chests')->where('id', $editing)->first() : null;
        abort_if($editing && ! $chest, 404);
        $cells = $chest ? DB::table('treasure_cells as c')->join('villages as v', 'v.id', '=', 'c.village_id')
            ->where('chest_id', $editing)->pluck('v.hex_id')->all() : [];
        $rows = DB::table('treasure_chests as t')->join('items as i', 'i.id', '=', 't.item_id')
            ->join('villages as v', 'v.id', '=', 't.village_id')->select('t.*', 'i.name as item', 'v.hex_id')
            ->selectSub(DB::table('treasure_cells')->selectRaw('COUNT(*)')->whereColumn('chest_id', 't.id'), 'candidates')
            ->orderByDesc('t.id')->paginate(20);

        return view('settings.operations.treasures', compact('chest', 'rows', 'cells') + ['items' => $this->items()]);
    }

    public function saveTreasure(Request $request, TreasureChests $boxes, ?int $id = null)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60', Rule::unique('treasure_chests')->ignore($id)],
            'item_id' => 'required|integer|exists:items,id', 'quantity' => 'required|integer|min:1|max:99',
            'enabled' => 'required|boolean', 'cells' => 'required|array|min:2|max:500', 'cells.*' => 'required|string|distinct|max:24']);
        $boxes->save($id, $data);

        return redirect()->route('settings.treasures')->with('message', '宝箱を保存しました。');
    }

    // この画面では討伐工房の単一素材レシピだけを変更できる。
    private function recipes()
    {
        return DB::table('craft_recipes as r')->join('craft_recipe_ingredients as m', 'm.recipe_id', '=', 'r.id')
            ->whereRaw('substr(r.code,1,7) = ?', ['spirit_']);
    }

    public function forge()
    {
        $rows = $this->recipes()->join('items as i', 'i.id', '=', 'm.item_id')->join('items as p', 'p.id', '=', 'r.output_item_id')
            ->orderBy('r.id')->get(['r.id', 'm.quantity', 'i.name', 'p.name as product']);

        return view('settings.operations.forge', compact('rows'));
    }

    public function cost(Request $request, int $id)
    {
        $quantity = $request->validate(['quantity' => 'required|integer|min:1|max:999'])['quantity'];
        $ingredient = $this->recipes()->where('r.id', $id)->sole(['m.item_id']);
        DB::table('craft_recipe_ingredients')->where(['recipe_id' => $id, 'item_id' => $ingredient->item_id])->update(compact('quantity'));

        return back()->with('message','必要数を更新しました。');
    }
}

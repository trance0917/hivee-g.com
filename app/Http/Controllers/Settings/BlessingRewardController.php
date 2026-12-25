<?php

namespace App\Http\Controllers\Settings;

use App\Services\RewardCatalog;
use App\Services\ShopCatalog;
use App\Services\TerrainBlessings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BlessingRewardController
{
    /** 段階は固定。全地形共通の報酬だけを運営が変更できる。 */
    public function index(ShopCatalog $shop)
    {
        return view('settings.operations.blessings', ['props' => [
            'rows' => TerrainBlessings::rewards(), 'items' => RewardCatalog::items($shop),
            'endpoint' => route('settings.blessings.index', [], false), 'token' => csrf_token(),
        ]]);
    }

    public function update(Request $request, int $threshold)
    {
        // 両方を明示した更新だけを受け付ける。空配列＋0枚で未設定に戻す。
        $data = $request->validate([
            'coins' => 'required|numeric|integer|between:0,1000000',
            'items' => 'present|array|list|max:50',
            'items.*' => 'array:item_id,quantity',
            'items.*.item_id' => 'required|numeric|integer|min:1|distinct',
            'items.*.quantity' => 'required|numeric|integer|between:1,999',
        ], [
            'coins.*' => '無償コインは0〜1,000,000枚の整数で指定してください。',
            'items.max' => 'アイテムは50種類まで追加できます。',
            'items.*.item_id.distinct' => '同じ品目の個数はまとめて指定してください。',
            'items.*.quantity.*' => '個数は1〜999個の整数で指定してください。',
        ]);
        DB::transaction(function () use ($threshold, $data) {
            $row = DB::table('blessing_rewards')->where('threshold', $threshold);
            abort_unless((clone $row)->lockForUpdate()->first(), 404);
            $ids = array_column($data['items'], 'item_id');
            if ($ids && count($ids) !== DB::table('items')->whereIn('id', $ids)->sharedLock()->get(['id'])->count()) {
                throw ValidationException::withMessages(['items' => '選んだアイテムが見つかりません。']);
            }
            // 未設定へ戻しても、既に配布したプレイヤーの記録は維持する。
            $row->update(['coins' => $data['coins']]);
            DB::table('blessing_reward_items')->where('threshold', $threshold)->delete();
            $lines = [];
            foreach ($data['items'] as $position => $item) {
                $lines[] = compact('threshold', 'position') + $item;
            }
            if ($lines) {
                DB::table('blessing_reward_items')->insert($lines);
            }
        }, 3);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return redirect()->route('settings.blessings.index')->with('message', $threshold.'個の報酬を保存しました。');
    }
}

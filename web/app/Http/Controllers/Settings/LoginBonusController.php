<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Services\LoginBonus;
use App\Services\LoginBonusEffects;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class LoginBonusController extends Controller
{
    public function index(Request $request)
    {
        $input = $request->validate(['day' => ['sometimes', 'numeric', 'integer', 'between:0,4294967295']]);
        $day = (int) ($input['day'] ?? 0);
        $schedule = DB::table('login_bonus_rewards as r')->join('items as i', 'i.id', '=', 'r.item_id')
            ->join('login_bonus_days as d', 'd.streak_day', '=', 'r.streak_day')
            ->orderBy('r.streak_day')->orderBy('r.item_id')
            ->get(['r.streak_day', 'r.item_id', 'r.quantity', 'i.name', 'd.select_count'])->groupBy('streak_day');

        // 個別設定がない日は、現在適用されている既定の候補と選択数を編集の初期値にする。
        return view('settings.login-bonuses', ['day' => $day, 'schedule' => $schedule,
            'current' => $schedule->get($day) ?? $schedule->get(0) ?? collect(),
            'maxChoices' => LoginBonus::MAX_CHOICES, 'maxSelect' => LoginBonus::MAX_SELECT,
            'items' => $this->rewardItems()]);
    }

    /** 収穫品など販売対象外の品目も報酬にできる。詳細は分類ごとに一括取得し、選択時の追加通信を避ける。 */
    private function rewardItems(): array
    {
        $items = Item::with('category:id,code,name')->orderBy('name')->orderBy('id')
            // 討伐素材と専用画像のない村独自品を画像判定で区別する。
            ->get(['id', 'code', 'name', 'category_id', 'rarity', 'unit_weight', 'description', 'is_village_collectible']);
        LoginBonusEffects::load($items);
        $items->where('category.code', 'harvest')->load('harvestSlots:id,item_id,terrain_code', 'harvestSlots.terrain:code,name');

        return $items->map(function (Item $item): array {
            $category = $item->category;
            // 専用画像のない村独自品には、村の収穫情報と同じクリスタルを使う。
            $path = 'assets/images/items/'.rawurlencode($category->code).'/'.rawurlencode($item->code).'.webp';
            if ($item->is_village_collectible && ! is_file(public_path($path))) {
                $path = 'assets/images/items/shared/village-unique.svg';
            }

            return [
                'id' => $item->id, 'code' => $item->code, 'name' => $item->name,
                'category' => $category->code, 'category_name' => $category->name,
                'rarity' => $item->rarity, 'unit_weight' => $item->unit_weight,
                'description' => $item->description,
                'image' => asset($path),
                'effects' => $this->itemEffects($item),
            ];
        })->all();
    }

    /** プレイヤーに適用される効果だけを表示し、素材の場合は管理画面用に収穫地を案内する。 */
    private function itemEffects(Item $item): array
    {
        if ($item->category->code === 'harvest') {
            $terrains = $item->harvestSlots->pluck('terrain.name')->filter()->unique()->sort()->implode('・');

            return $terrains === '' ? [] : ['収穫できる地形　'.$terrains];
        }

        return LoginBonusEffects::describe($item);
    }

    public function save(Request $request)
    {
        // フォームの数値文字列を許可しつつ、JSONのtrueが整数の1として通るのを防ぐ。
        $input = $request->validate([
            'day' => ['bail', 'required', 'numeric', 'integer', 'between:0,4294967295'],
            'select_count' => ['bail', 'required', 'numeric', 'integer', 'between:1,'.LoginBonus::MAX_SELECT],
            'items' => ['bail', 'required', 'array', 'between:1,'.LoginBonus::MAX_CHOICES],
            'items.*' => ['array:item_id,quantity'],
            'items.*.item_id' => ['bail', 'required', 'numeric', 'integer', 'distinct', 'exists:items,id'],
            'items.*.quantity' => ['bail', 'required', 'numeric', 'integer', 'between:1,65535'],
        ], [
            'select_count.*' => '選べる種類数は1〜'.LoginBonus::MAX_SELECT.'の整数で指定してください。',
            'items.required' => '報酬の候補を1種類以上登録してください。',
            'items.between' => '報酬の候補は'.LoginBonus::MAX_CHOICES.'種類までです。',
            'items.*.item_id.distinct' => '同じ品目を複数の候補にはできません。',
            'items.*.item_id.*' => '各候補に品目を選んでください。',
            'items.*.quantity.*' => '各候補の個数は1〜65,535の整数で指定してください。',
        ]);
        // 個数に関係なく、1つの品目がプレイヤーの選択枠を1つ使う。
        if ($input['select_count'] > count($input['items'])) {
            throw ValidationException::withMessages(['select_count' => '選べる種類数が候補の数を超えています。']);
        }
        $day = (int) $input['day'];
        DB::transaction(function () use ($day, $input) {
            // 同じ日への上書きが重なっても選択数と候補が混ざらないよう、先に日別行を確保する。
            DB::table('login_bonus_days')->upsert([
                ['streak_day' => $day, 'select_count' => $input['select_count']],
            ], ['streak_day'], ['select_count']);
            DB::table('login_bonus_rewards')->where('streak_day', $day)->delete();
            $rows = [];
            foreach ($input['items'] as $item) {
                $rows[] = ['streak_day' => $day, 'item_id' => $item['item_id'], 'quantity' => $item['quantity']];
            }
            DB::table('login_bonus_rewards')->insert($rows);
        }, 3);

        return redirect()->route('settings.login-bonuses.index', ['day' => $day])->with('status', '報酬を保存しました。');
    }

    public function remove(Request $request)
    {
        $input = $request->validate(['day' => ['bail', 'required', 'numeric', 'integer', 'between:1,4294967295']]);
        DB::transaction(function () use ($input) {
            // 保存と同じ順にロックし、候補と選択数の両方を既定へ戻す。
            $setting = DB::table('login_bonus_days')->where('streak_day', $input['day']);
            if ($setting->lockForUpdate()->first()) {
                DB::table('login_bonus_rewards')->where('streak_day', $input['day'])->delete();
                $setting->delete();
            }
        }, 3);

        return redirect()->route('settings.login-bonuses.index', ['day' => $input['day']])->with('status', 'この日を既定報酬に戻しました。');
    }
}

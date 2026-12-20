<?php

namespace App\Http\Controllers\Settings;

use App\Enums\CharacterSpecialty;
use App\Http\Controllers\Controller;
use App\Models\ConsumableEffect;
use App\Models\Item;
use App\Services\LoginBonus;
use App\Services\WeaponEffects;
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
        $items->where('category.code', 'consumable')->load('consumableEffects');
        $items->where('category.code', 'equipment')->load('equipmentDefinition.effects', 'equipmentDefinition.weaponType.effects');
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

    /** プレイヤーに適用される効果だけを表示し、素材の場合は収穫地を案内する。 */
    private function itemEffects(Item $item): array
    {
        if ($item->category->code === 'harvest') {
            $terrains = $item->harvestSlots->pluck('terrain.name')->filter()->unique()->sort()->implode('・');

            return $terrains === '' ? [] : ['収穫できる地形　'.$terrains];
        }
        if ($item->category->code === 'equipment' && $item->equipmentDefinition?->weaponType) {
            $weapon = WeaponEffects::describe($item->equipmentDefinition);
            $specialty = $weapon['specialty'] === CharacterSpecialty::Hunting->value ? '狩猟' : '採集';

            return [
                ...$weapon['base']->map(fn (string $line) => $weapon['type'].'装備時　'.$line),
                ...$weapon['bonus']->map(fn (string $line) => $specialty.'系の追加効果　'.$line),
            ];
        }
        if ($item->category->code !== 'consumable') {
            return [];
        }
        // 討伐専用品は消費効果マスタを通さず、出発時の定義を参照する。
        if (str_starts_with($item->code, 'boss_') && ($supply = \App\Services\Bosses\Catalog::supplies()[$item->code] ?? null)) {
            return [$supply['label'], $supply['kind'] === 'heal' ? '駐屯中・現地待機中に使用' : '討伐への派遣1回の間有効'];
        }
        // 大鷲は妖精の詳細画面から直接使うため、消費効果マスタに行を持たない。
        if ($item->code === 'basket_eagle') {
            return ['駐屯中の妖精1体のバッグの中身をすべて倉庫へ転送'];
        }

        return $item->consumableEffects->flatMap(function (ConsumableEffect $effect): array {
            $value = $effect->value;
            // 倉庫で使用できない無効な効果量・期間を、報酬の効果として案内しない。
            if ($value <= 0 || ($effect->duration_seconds !== null && $effect->duration_seconds <= 0)) {
                return [];
            }

            // 花蜜の値は加算率ではなく、1個だけ使ったときの最終倍率。
            return match ($effect->effect_code) {
                'additional_harvest_draws' => ["遠征に参加する全員の通常抽選 +{$value}回", '鈴の持ち込みは妖精1体につき合計 +3回まで'],
                'expedition_exp_percent' => ["遠征に参加する全員の獲得経験値が通常の{$value}%に", '花蜜は妖精1体につき1個まで。併用時は強い順に上乗せ分の全量・1/2・1/3を加算'],
                'warehouse_capacity' => ["倉庫の容量 +{$value}個（".$this->durationLabel($effect->duration_seconds).'）'],
                'village_transfer_reset' => ['村移籍の待機時間を即時解除'],
                default => [],
            };
        })->all();
    }

    /** 倉庫拡張の期限は使った時点から数える。秒数を丸めて実際より長く表示しない。 */
    private function durationLabel(?int $seconds): string
    {
        if ($seconds === null) {
            return '永久';
        }
        $label = '';
        foreach ([86400 => '日', 3600 => '時間', 60 => '分', 1 => '秒'] as $unit => $name) {
            if ($seconds >= $unit) {
                $label .= intdiv($seconds, $unit).$name;
                $seconds %= $unit;
            }
        }

        return $label;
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

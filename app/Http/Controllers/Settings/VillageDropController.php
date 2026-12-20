<?php

namespace App\Http\Controllers\Settings;

use App\Enums\VillageDropSource;
use App\Http\Controllers\Controller;
use App\Services\VillageDropSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class VillageDropController extends Controller
{
    public function index(Request $request, VillageDropSettings $settings): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:64'],
            'source' => ['sometimes', Rule::enum(VillageDropSource::class)],
            'hex' => ['nullable', 'string', 'regex:/^[0-9a-f]{15}$/D'],
        ]);
        $q = $filters['q'] ?? '';
        $source = VillageDropSource::from($filters['source'] ?? 'fairy');

        // 未命名の村も、地形名または地図上のH3セルIDで見つけられるようにする。
        $base = DB::table('villages as v')->join('terrains as t', 'v.terrain_code', '=', 't.code')
            ->select(['v.id', 'v.hex_id', 't.name as terrain_name'])
            ->selectRaw("COALESCE(NULLIF(v.name, ''), t.name) as name");
        $village = empty($filters['hex']) ? null : (clone $base)->where('v.hex_id', $filters['hex'])->firstOrFail();
        $villages = $base
            ->leftJoin('village_special_drop_tables as f', 'f.village_id', '=', 'v.id')
            ->leftJoin('village_gps_drop_tables as g', 'g.village_id', '=', 'v.id')
            ->selectRaw('f.village_id IS NOT NULL as has_fairy, g.village_id IS NOT NULL as has_gps')
            ->when($q !== '', function ($query) use ($q) {
                $text = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $query->whereRaw("(v.name LIKE ? ESCAPE '!' OR t.name LIKE ? ESCAPE '!' OR v.hex_id LIKE ? ESCAPE '!')", [$text, $text, $text]);
            })
            ->orderByRaw('CASE WHEN f.village_id IS NULL AND g.village_id IS NULL THEN 1 ELSE 0 END')
            ->orderBy('v.id')->paginate(15)->withQueryString();
        $state = $village ? $settings->snapshot($village->id, $source) : null;

        return view('settings.village-drops', [
            'q' => $q, 'source' => $source->value, 'village' => $village, 'villages' => $villages,
            'normalRate' => number_format(($state['normal'] ?? 0) / 100, 2, '.', ''),
            'rareRate' => number_format(($state['rare'] ?? 0) / 100, 2, '.', ''),
            'stock' => $state['stock'] ?? [], 'version' => $state['version'] ?? '',
            'items' => $village ? $this->catalog() : [],
        ]);
    }

    /** 全カテゴリから配置できる。専用画像がない品は村独自品の共通画像で表示。 */
    private function catalog(): array
    {
        return DB::table('items as i')->join('item_categories as c', 'c.id', '=', 'i.category_id')
            ->orderBy('i.name')->orderBy('i.id')
            ->get(['i.id', 'i.name', 'i.code', 'i.description', 'i.rarity', 'c.code as category', 'c.name as category_name'])
            ->map(function ($item) {
                $path = 'assets/images/items/'.rawurlencode($item->category).'/'.rawurlencode($item->code).'.webp';

                return (array) $item + ['image' => asset(is_file(public_path($path)) ? $path : 'assets/images/items/shared/village-unique.svg')];
            })->all();
    }

    public function save(Request $request, string $hex, VillageDropSource $source, VillageDropSettings $settings): RedirectResponse
    {
        // 途中までしか届かなかったフォームを「残りの品の配置を解除」と扱わない。
        $percent = ['bail', 'required', 'numeric', 'regex:/^[0-9]{1,3}(?:\.[0-9]{1,2})?$/D', 'between:0,100'];
        $input = $request->validate([
            'version' => ['required', 'string', 'size:64'],
            'items_complete' => ['required', 'in:1'],
            'normal_rate' => $percent,
            'rare_rate' => $percent,
            'items' => ['sometimes', 'array', 'list'],
            'items.*' => ['array:item_id,rarity,weight,remaining_quantity'],
            'items.*.item_id' => ['required', 'numeric', 'integer', 'min:1'],
            'items.*.rarity' => ['required', 'in:normal,rare'],
            'items.*.weight' => ['required', 'numeric', 'integer', 'between:1,4294967295'],
            'items.*.remaining_quantity' => ['required', 'numeric', 'integer', 'between:0,4294967295'],
        ], [
            'version.*' => '画面を開き直してください。',
            'items_complete.*' => 'すべての配置を受信できなかったため保存を中止しました。',
            'normal_rate.*' => 'ノーマル率は0〜100％を小数第2位までで指定してください。',
            'rare_rate.*' => 'レア率は0〜100％を小数第2位までで指定してください。',
            'items.*.weight.*' => '重みは1以上の整数で指定してください。',
            'items.*.remaining_quantity.*' => '残数は0以上の整数で指定してください。',
            'items.*.rarity.*' => '配置先はノーマルかレアを指定してください。',
            'items.*.item_id.*' => '配置する品目を選んでください。',
        ]);
        $settings->save($hex, $source, $input);

        return to_route('settings.village-drops.index', ['hex' => $hex, 'source' => $source->value])
            ->with('status', ($source === VillageDropSource::Gps ? 'GPS収穫' : '妖精の遠征').'の村独自ドロップを保存しました。');
    }
}

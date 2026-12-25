<?php

namespace App\Http\Controllers\Settings;

use App\Enums\CharacterSpecialty;
use App\Http\Controllers\Controller;
use App\Models\Terrain;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class TerrainHarvestController extends Controller
{
    public function index(): View
    {
        return view('settings.terrain-harvest', ['terrains' => Terrain::orderBy('sort_order')->orderBy('code')->get()]);
    }

    public function drops(): View
    {
        // 地形を起点に一括取得し、収穫品がまだない地形も残す。村独自枠やボスの報酬は含めない。
        $rows = DB::table('terrains as t')
            ->leftJoin('terrain_harvest_items as s', 's.terrain_code', '=', 't.code')
            ->leftJoin('items as i', 'i.id', '=', 's.item_id')
            ->leftJoin('item_categories as c', 'c.id', '=', 'i.category_id')
            ->orderBy('t.sort_order')->orderBy('t.code')
            ->get(['t.code as terrain_code', 't.name as terrain_name', 't.color', 's.specialty', 's.rarity',
                'i.id', 'i.code', 'i.name', 'i.description', 'i.unit_weight', 'c.code as category_code']);

        $terrains = [];
        foreach ($rows->groupBy('terrain_code') as $group) {
            $terrain = $group->first();
            $items = [];
            foreach ($group as $row) {
                if ($row->id === null) {
                    continue;
                }
                // マスタ管理と同じ画像を使い、差し替え中の未制作画像は空き枠と区別する。
                $image = 'assets/images/items/'.rawurlencode($row->category_code).'/'.rawurlencode($row->code).'.webp';
                $items[$row->specialty ?? 0][$row->rarity] = [
                    'id' => (int) $row->id, 'code' => $row->code, 'name' => $row->name,
                    'description' => $row->description, 'unit_weight' => (int) $row->unit_weight,
                    'image_url' => is_file(public_path($image)) ? asset($image) : null,
                ];
            }

            // レア度は品目の表示用グレードではなく収穫枠で判定し、未設定でも後ろの列を詰めない。
            $slots = [];
            foreach ([CharacterSpecialty::Hunting, CharacterSpecialty::Gathering] as $specialty) {
                foreach (['normal', 'rare', 'super_rare'] as $rarity) {
                    $slots[] = ['specialty' => $specialty->value, 'rarity' => $rarity,
                        'item' => $items[$specialty->value][$rarity] ?? null];
                }
            }
            $slots[] = ['specialty' => null, 'rarity' => 'epic', 'item' => $items[0]['epic'] ?? null];
            $terrains[] = ['code' => $terrain->terrain_code, 'name' => $terrain->terrain_name,
                'color' => $terrain->color, 'slots' => $slots];
        }

        return view('settings.terrain-drops', ['terrains' => $terrains]);
    }

    public function update(Request $request, string $terrain): RedirectResponse
    {
        $data = $request->validate(['seconds' => ['required', 'integer', 'between:0,65535'],
            'expected_seconds' => ['required', 'integer', 'between:0,65535']], [
            'seconds.*' => '滞在時間は0～65,535秒の整数で入力してください。',
        ]);
        return DB::transaction(function () use ($terrain, $data) {
            $row = Terrain::lockForUpdate()->findOrFail($terrain);
            if ($row->harvest_seconds !== (int) $data['expected_seconds']) {
                return to_route('settings.terrain-harvest.index')->withErrors(['seconds' => '滞在時間は既に変更されています。現在の秒数を確認してください。']);
            }
            $row->harvest_seconds = (int) $data['seconds'];
            $row->save();

            return to_route('settings.terrain-harvest.index')->with('status', $row->name.'の滞在時間を'.number_format($data['seconds']).'秒に設定しました。');
        }, 3);
    }
}

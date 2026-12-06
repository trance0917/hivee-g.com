<?php

namespace App\Http\Controllers\Settings;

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

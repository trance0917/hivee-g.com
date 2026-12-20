<?php

namespace App\Http\Controllers\Settings;

use App\Models\BossEvent;
use App\Services\Bosses\BossSetup;
use App\Services\Bosses\Catalog;
use App\Services\Bosses\RewardRates;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class BossSettingsController
{
    private const STATES = [
        'scheduled' => '予約済み', 'preview' => '予告中', 'active' => '開催中',
        'settling' => '集計中', 'won' => '討伐成功', 'timeout' => '時間切れ',
    ];

    // 地図と同じ対応表を画面ごとに一度だけ取得し、開催コードや保存済みの設定は変えない。
    private function assetPaths(): array
    {
        return File::json(resource_path('boss-assets.json'), JSON_THROW_ON_ERROR);
    }

    private function events()
    {
        return BossEvent::join('villages as v', 'v.id', '=', 'boss_events.village_id')
            ->select('boss_events.*', 'v.hex_id', 'v.name as village_name');
    }

    public function index(Request $r)
    {
        $filters = $r->validate([
            'code' => ['nullable', 'string', Rule::in(array_keys(Catalog::BOSSES))],
            'status' => ['nullable', 'string', Rule::in(array_keys(self::STATES))],
            'q' => 'nullable|string|max:80',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
        ]);
        // 表示と絞り込みは同じ時点・同じ計算式。終了時刻を迎えても戦闘確定前に時間切れとしない。
        $now = now()->timestamp;
        $state = "CASE WHEN ended_at IS NOT NULL THEN CASE WHEN hp = 0 THEN 'won' ELSE 'timeout' END
            WHEN ends_at <= ? THEN 'settling' WHEN starts_at <= ? THEN 'active'
            WHEN visible_at <= ? THEN 'preview' ELSE 'scheduled' END";
        $query = $this->events()->selectRaw($state.' AS event_state', [$now, $now, $now]);
        if (isset($filters['status'])) {
            $query->whereRaw($state.' = ?', [$now, $now, $now, $filters['status']]);
        }
        if (isset($filters['code'])) {
            $query->where('boss_events.rules->code', $filters['code']);
        }
        if (isset($filters['q'])) {
            $search = '%'.$filters['q'].'%';
            $query->where(fn ($q) => $q->where('v.hex_id', 'like', $search)->orWhere('v.name', 'like', $search));
        }
        if (isset($filters['from'])) {
            $query->where('starts_at', '>=', CarbonImmutable::parse($filters['from'], BossSetup::ZONE)->timestamp);
        }
        if (isset($filters['to'])) {
            $query->where('starts_at', '<', CarbonImmutable::parse($filters['to'], BossSetup::ZONE)->addDay()->timestamp);
        }

        return view('settings.bosses', [
            'assetPaths' => $this->assetPaths(),
            'events' => $query->latest('starts_at')->latest('boss_events.id')->paginate(25)->withQueryString(),
            'all' => Catalog::BOSSES, 'states' => self::STATES, 'filters' => $filters,
        ]);
    }

    public function form(Request $r)
    {
        // 候補マスと素材の取得はモーダルを開いたときだけ。複製元とテンプレートは併用しない。
        $r->validate([
            'code' => ['nullable', 'string', Rule::in(array_keys(Catalog::BOSSES))],
            'copy' => 'nullable|integer|min:1|prohibits:template,code',
            'template' => 'nullable|integer|min:1',
        ]);
        $code = $r->input('code') ?? array_key_first(Catalog::BOSSES);
        $copy = $r->integer('copy');
        $selected = $r->integer('template');
        $settings = [];
        // 既存の開催条件も再利用可能。素材名だけは最新マスタを使う。
        if ($copy) {
            $settings = BossSetup::fromEvent($this->events()->findOrFail($copy));
            $code = $settings['code'];
        }
        $templates = DB::table('boss_templates')->where('boss_code', $code);
        if ($selected) {
            $row = (clone $templates)->find($selected);
            abort_unless($row, 404);
            $settings = json_decode($row->settings, true, flags: JSON_THROW_ON_ERROR);
        }
        $boss = Catalog::templates()[$code] ?? abort(404);
        // 品目を記録していない旧テンプレートは従来の標準品目で開く。
        $settings['drop_ids'] ??= RewardRates::dropIds($boss);
        // 複製時は元のマス、新規時は推奨地形の近くに地図を開く。候補を勝手に確定しない。
        $cell = isset($settings['hex']) ? $this->villages()->where('v.hex_id', $settings['hex'])->first() : null;
        $center = $cell ?? $this->villages()->where('t.name', $boss['area'])->first();

        return response()->view('settings.bosses.form', [
            'assetPaths' => $this->assetPaths(),
            'items' => Catalog::rewardItems()->orderBy('i.id')->get()->keyBy('id'),
            'boss' => $boss, 'values' => $settings + $boss + ['scale' => 100, 'period' => 30, 'lead' => 0],
            'all' => Catalog::BOSSES, 'cell' => $cell, 'center' => $center, 'templates' => $templates->orderBy('name')->get(['id', 'name']),
            'selected' => $selected, 'copy' => $copy, 'leads' => BossSetup::LEADS,
        ])->header('Cache-Control', 'private, no-store');
    }

    private function villages()
    {
        return DB::table('villages as v')->join('terrains as t', 't.code', '=', 'v.terrain_code')
            ->select('v.hex_id', 'v.name', 'v.latitude', 'v.longitude', 't.name as terrain_name');
    }

    public function cells(Request $r)
    {
        // 遠方の村を検索して地図を移動。村名のない海や山も地形名で探せるようにする。
        $q = $r->validate(['q' => 'required|string|max:64'])['q'];
        $text = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        return response()->json($this->villages()
            ->whereRaw("(v.name LIKE ? ESCAPE '!' OR t.name LIKE ? ESCAPE '!' OR v.hex_id LIKE ? ESCAPE '!')", [$text, $text, $text])
            ->orderByRaw('CASE WHEN v.hex_id = ? OR v.name = ? THEN 0 ELSE 1 END', [$q, $q])
            ->orderBy('v.id')->limit(12)->get());
    }

    public function storeTemplate(Request $r)
    {
        $name = $r->validate(['template_name' => 'required|string|max:60'], [
            'template_name.required' => 'テンプレート名を入力してください。',
            'template_name.max' => 'テンプレート名は60文字以内で入力してください。',
        ])['template_name'];
        $settings = BossSetup::validate($r, true);
        $code = $settings['code'];
        unset($settings['code']);
        // 同じボスで同名の保存が重なっても、以前の設定を上書きしない。
        try {
            $id = DB::table('boss_templates')->insertGetId([
                'boss_code' => $code, 'name' => $name, 'settings' => json_encode($settings, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['template_name' => 'このボスには同名のテンプレートがあります。別の名前で保存してください。']);
        }

        return response()->json(compact('id', 'name'), 201);
    }

    public function store(Request $r)
    {
        $event = BossSetup::schedule(BossSetup::validate($r));
        $r->session()->flash('message', $event->rules['name'].'の出現を登録しました。');

        return $r->expectsJson()
            ? response()->json(['id' => $event->id], 201)
            : redirect()->route('settings.bosses');
    }
}

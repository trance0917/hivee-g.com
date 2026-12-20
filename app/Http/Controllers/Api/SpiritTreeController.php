<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Village;
use App\Services\SpiritTreeGrowth;
use App\Services\SpiritTreeOffering;
use App\Services\SpiritTreePreference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class SpiritTreeController extends Controller
{
    public function show(Request $request, Village $village): JsonResponse
    {
        abort_unless($village->hasSpiritTree(), 404);
        $viewer = $request->user();
        $home = $viewer->village_id === $village->id;

        // 現在の所属を集計条件にしない。以前の村でも自分の通算値だけは振り返れる。
        $totals = DB::table('spirit_tree_events')
            ->where(['village_id' => $village->id, 'user_id' => $viewer->id, 'kind' => 'offering'])
            ->selectRaw('COUNT(*) AS times, SUM(quantity) AS quantity, SUM(total_exp) AS total_exp')->first();
        $mastery = DB::table('village_mastery_contributions')
            ->where(['home_id' => $village->id, 'user_id' => $viewer->id])->value('contribution_bps');
        $thresholds = $village->experienceThresholds();

        return response()->json([
            'name' => $village->display_name ?? '名もなき村',
            'level' => $village->level,
            'is_home' => $home,
            'achievements' => [
                'mastery' => (int) $mastery / 100,
                'count' => (int) $totals->times,
                'quantity' => (int) $totals->quantity,
                'total_exp' => (int) $totals->total_exp,
            ],
        ] + ($home ? [
            'exp' => $village->exp,
            'level_start' => $thresholds[$village->level],
            'next_exp' => $thresholds[$village->level + 1] ?? null,
            'preferences' => SpiritTreePreference::current(),
            'goal' => SpiritTreeGrowth::current($village),
        ] : []));
    }

    public function history(Request $request, Village $village): JsonResponse
    {
        abort_unless($village->hasSpiritTree(), 404);
        $input = $request->validate([
            'filter' => ['sometimes', 'string', 'in:milestones,offerings,all'],
            'mine' => ['sometimes', 'boolean'],
            'before' => ['sometimes', 'integer', 'min:1'],
        ]);
        $filter = $input['filter'] ?? 'milestones';
        $mine = $request->boolean('mine');
        $viewer = $request->user();
        $milestones = $filter === 'milestones' && ! $mine;
        // 公開用の節目では個別の奉納や名前を取得しない。村外からの絞り込みの変更も禁止する。
        abort_unless($milestones || $viewer->village_id === $village->id, 403);
        $query = DB::table('spirit_tree_events as e')->where('e.village_id', $village->id)
            ->select('e.id', 'e.kind', 'e.importance', 'e.before_level', 'e.after_level', 'e.created_at');
        if ($milestones) {
            $query->where('e.kind', 'level_up');
        } else {
            $query->leftJoin('users as u', function ($join) {
                $join->on('u.id', '=', 'e.user_id')->whereNull('u.deleted_at');
            })->addSelect('e.quantity', 'e.total_exp', 'e.tree_exp', 'e.items', 'u.name');
            if ($filter === 'offerings' || $mine) {
                $query->where('e.kind', 'offering');
            }
            if ($mine) {
                $query->where('e.user_id', $viewer->id);
            }
        }

        // 読み進めている途中で別の村人が奉納しても、次のページに重複させない。
        if (isset($input['before'])) {
            $query->where('e.id', '<', $input['before']);
        }
        $rows = $query->orderByDesc('e.id')->limit(21)->get();
        $events = $rows->take(20)->map(static function ($row) {
            return [
                'id' => (int) $row->id,
                'kind' => $row->kind,
                'importance' => (int) $row->importance,
                'before_level' => (int) $row->before_level,
                'after_level' => (int) $row->after_level,
                'created_at' => Carbon::parse($row->created_at)->toIso8601String(),
            ] + ($row->kind === 'offering' ? [
                'name' => $row->name ?? '退会済みの村人',
                'quantity' => (int) $row->quantity,
                'total_exp' => (int) $row->total_exp,
                'tree_exp' => (int) $row->tree_exp,
                'items' => json_decode($row->items, true, flags: JSON_THROW_ON_ERROR),
            ] : []);
        });

        return response()->json(['events' => $events, 'next_before' => $rows->count() > 20 ? $events->last()['id'] : null]);
    }

    public function offerings(Request $request, Village $village, SpiritTreeOffering $service): JsonResponse
    {
        return response()->json($service->choices($request->user(), $village));
    }

    public function store(Request $request, Village $village, SpiritTreeOffering $service): JsonResponse
    {
        // 単価は確認画面との一致を検査するための値。付与量はサーバーで再計算する。
        $input = $request->validate([
            'reference' => ['required', 'uuid'],
            'previous_transfer' => ['present', 'nullable', 'uuid'],
            'next_milestone' => ['required', 'integer', 'min:5'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'items.*' => ['array:item_id,quantity,unit_exp'],
            'items.*.item_id' => ['required', 'integer', 'distinct', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'between:1,9999'],
            'items.*.unit_exp' => ['required', 'integer', 'min:0'],
        ]);

        return response()->json($service->contribute($request->user(), $village, $input));
    }
}

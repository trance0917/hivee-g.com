<?php

namespace App\Services;

use App\Models\HarvestExpeditionMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class ResidentRecord
{
    /** 公開用の実績と装着品だけを返す。報酬の未受取分・他人のバッグや倉庫は含めない。 */
    public static function for(User $resident): array
    {
        $mastery = DB::table('user_hunting_masteries')->where('user_id', $resident->id)->where('harvest_count', '>', 0)
            ->selectRaw('COUNT(*) AS visited, COALESCE(SUM(mastery_bps), 0) AS total, COUNT(CASE WHEN mastery_bps = 10000 THEN 1 END) AS mastered')->first();
        $totals = ['rare' => 0, 'super_rare' => 0, 'epic' => 0];
        $rewards = HarvestExpeditionMember::where('user_id', $resident->id)->where('cancelled', false)
            ->where(fn ($q) => $q->whereNotNull('settled_at')->orWhereHas('expedition', fn ($t) => $t->where('state', 'done')))
            ->whereNotNull('rewards')->select(['id', 'rewards'])->lazyById(250);
        foreach ($rewards as $report) {
            foreach ($report->rewards as $item) {
                if (isset($totals[$item['rarity']])) {
                    $totals[$item['rarity']] += $item['quantity'];
                }
            }
        }
        $fairies = $resident->characters()->orderBy('slot')->orderBy('id')
            ->with('equippedItems:items.id,items.name,items.code')->get(['id','name','level','specialty']);
        return [
            'visited' => (int) $mastery->visited, 'mastery' => $mastery->total / 100, 'mastered' => (int) $mastery->mastered,
            'contribution' => (int) DB::table('village_mastery_contributions')->where('user_id', $resident->id)
                ->where('home_id', $resident->village_id)->value('contribution_bps') / 100,
            'loot' => $totals,
            'fairies' => $fairies->map(fn ($fairy) => ['id' => $fairy->id, 'name' => $fairy->name,
                'level' => $fairy->level, 'specialty' => $fairy->specialty->value,
                'equipment' => $fairy->equippedItems->mapWithKeys(fn ($item) => [
                    $item->pivot->slot_code => ['code' => $item->code, 'name' => $item->name],
                ])]),
        ];
    }
}

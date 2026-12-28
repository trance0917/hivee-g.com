<?php

namespace App\Services;

use App\Models\HarvestExpeditionMember;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ResidentRecord
{
    private const MASTERED_BPS = 10_000;

    /** 手帳の件数と地図で同じ個人の収穫実績を使う。通過・駐屯だけのマスは含めない。 */
    private static function visitedGrounds(User $resident, ?User $viewer, ?string $source = null): Builder
    {
        // 両方で収穫したマスは本人の両地図に載せる。手帳の総数には従来どおり1回だけ加算する。
        $owner = $resident->is($viewer);
        abort_if($source === 'gps' && ! $owner, 403);
        // 現実の生活圏を推測されないよう、他人の手帳では妖精も収穫したマスだけを数える。
        return DB::table('user_hunting_masteries as m')
            ->where('m.user_id', $resident->id)->where('m.harvest_count', '>', 0)
            ->when(! $owner || $source === 'fairy', fn (Builder $query) => $query->whereColumn('m.harvest_count', '>', 'm.gps_harvest_count'))
            ->when($source === 'gps', fn (Builder $query) => $query->where('m.gps_harvest_count', '>', 0));
    }

    /** @return list<array{hex_id:string, mastered:bool}> */
    public static function huntingGrounds(User $resident, ?User $viewer = null, ?string $source = null): array
    {
        // 地図には二段階の区分だけを公開し、個々の狩場での回数や熟練度は返さない。
        return self::visitedGrounds($resident, $viewer, $source)
            ->join('villages as v', 'v.id', '=', 'm.target_id')
            ->orderBy('m.target_id')
            ->get(['v.hex_id', 'm.mastery_bps'])
            ->map(fn ($row) => ['hex_id' => $row->hex_id, 'mastered' => (int) $row->mastery_bps === self::MASTERED_BPS])
            ->all();
    }

    /** 公開用の実績と装着品だけを返す。報酬の未受取分・他人のバッグや倉庫は含めない。 */
    public static function for(User $resident, ?User $viewer = null): array
    {
        $mastery = self::visitedGrounds($resident, $viewer)
            ->selectRaw('COUNT(*) AS visited, COALESCE(SUM(m.mastery_bps), 0) AS total')
            ->selectRaw('COUNT(CASE WHEN m.mastery_bps = ? THEN 1 END) AS mastered', [self::MASTERED_BPS])
            ->first();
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

<?php

namespace App\Http\Controllers\Api;

use App\Enums\CharacterSpecialty;
use App\Http\Controllers\Controller;
use App\Models\HarvestExpedition;
use App\Models\HarvestExpeditionMember;
use App\Models\Item;
use App\Models\Village;
use App\Services\CharacterArrivals;
use App\Services\Bosses\BossTravel;
use App\Services\ExpeditionBooking;
use App\Services\ExpeditionClock;
use App\Services\CharacterBag;
use App\Services\ExpeditionRules;
use App\Services\FairyRange;
use App\Services\ExpeditionSupplies;
use App\Services\HarvestDropCalculator;
use App\Services\TravelBonuses;
use App\Services\WeaponEffects;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ExpeditionController extends Controller
{
    private const RESULT_PAGE_SIZE = 20;
    private const RESULT_TIME = 'COALESCE(owner_returns.last_settled_at, harvest_expeditions.return_at)';
    private const TRIP_RELATIONS = ['origin.terrain', 'target.terrain', 'members.fairy:id,name', 'members.owner:id,name'];

    public function index(Request $request, ExpeditionClock $clock, BossTravel $travel)
    {
        $clock->settle();
        $owner = $request->user();
        $own = fn ($q) => $q->where('user_id', $owner->id);
        $active = HarvestExpedition::whereIn('state', ['waiting', 'outbound', 'harvesting', 'returning'])
            ->where(fn ($q) => $q->whereHas('members', $own)->orWhere(fn ($q) => $q->where('mode', 'group')
                ->whereIn('state', ['waiting', 'outbound'])->where('harvest_at', '>', now())->has('members', '<', HarvestExpedition::MAX_MEMBERS)))->pluck('id');
        $recent = $this->resultsFor($owner->id)->limit(self::RESULT_PAGE_SIZE + 1)->pluck('id');
        $trips = HarvestExpedition::whereIn('id', $active->merge($recent->take(self::RESULT_PAGE_SIZE)))
            ->with(self::TRIP_RELATIONS)->latest('id')->get();

        // 既存の遠征同期に本人の派遣中IDと移動情報だけを同梱。全開催を定期取得しない。
        $bosses = $travel->active($owner->id);
        return ['bosses' => $bosses, 'now' => now()->toIso8601String(), 'unread_count' => $this->unreadCount($owner->id),
            'has_older_results' => $recent->count() > self::RESULT_PAGE_SIZE,
            'trips' => $this->descriptions($trips, $owner->id)];
    }

    private function resultsFor(int $owner)
    {
        $arrivals = HarvestExpeditionMember::where('user_id', $owner)->where('cancelled', false)
            ->select('expedition_id')->selectRaw('MAX(settled_at) AS last_settled_at')->groupBy('expedition_id');

        return HarvestExpedition::joinSub($arrivals, 'owner_returns', 'owner_returns.expedition_id', '=', 'harvest_expeditions.id')
            ->where(fn ($q) => $q->whereNotNull('owner_returns.last_settled_at')->orWhere('state', 'done'))
            ->select('harvest_expeditions.*')->selectRaw(self::RESULT_TIME.' AS owner_return_at')
            ->orderByDesc('owner_return_at')->orderByDesc('harvest_expeditions.id');
    }

    private function unreadCount(int $owner): int
    {
        return HarvestExpeditionMember::where('user_id', $owner)->where('cancelled', false)->whereNull('result_read_at')
            ->where(fn ($q) => $q->whereNotNull('settled_at')->orWhereHas('expedition', fn ($t) => $t->where('state', 'done')))->distinct()->count('expedition_id');
    }

    public function olderResults(Request $request)
    {
        $data = $request->validate(['before' => 'required|integer|min:1']);
        $owner = $request->user()->id;
        $before = $this->resultsFor($owner)->findOrFail($data['before']);
        $page = $this->resultsFor($owner)->where(fn ($q) => $q->whereRaw(self::RESULT_TIME.' < ?', [$before->owner_return_at])
            ->orWhere(fn ($tie) => $tie->whereRaw(self::RESULT_TIME.' = ?', [$before->owner_return_at])->where('id', '<', $before->id)))
            ->with(self::TRIP_RELATIONS)->limit(self::RESULT_PAGE_SIZE + 1)->get();

        return ['has_more' => $page->count() > self::RESULT_PAGE_SIZE,
            'trips' => $this->descriptions($page->take(self::RESULT_PAGE_SIZE), $owner)];
    }

    public function result(Request $request, int $id)
    {
        $owner = $request->user()->id;
        $trip = $this->resultsFor($owner)->with(self::TRIP_RELATIONS)->findOrFail($id);
        return $this->descriptions(collect([$trip]), $owner)->first();
    }

    public function readResult(Request $request, int $id)
    {
        $owner = $request->user()->id;
        $data = $request->validate([
            'character_ids' => ['sometimes', 'array', 'list', 'min:1', 'max:'.HarvestExpedition::MAX_MEMBERS],
            'character_ids.*' => ['integer', 'min:1', 'distinct'],
        ]);
        $trip = $this->resultsFor($owner)->findOrFail($id);
        // 同じ所有者が複数体出しても手帳には一件。再送しても最初の既読日時を保持する。
        $trip->members()->where('user_id', $owner)->whereNull('result_read_at')
            ->when(isset($data['character_ids']), fn ($query) => $query->whereIntegerInRaw('character_id', $data['character_ids']))
            ->when($trip->state !== 'done', fn ($q) => $q->whereNotNull('settled_at'))->update(['result_read_at' => now()]);

        return ['unread_count' => $this->unreadCount($owner)];
    }

    private function descriptions(Collection $trips, int $owner): Collection
    {
        // 予約時の効果と数量を保ち、過去の持ち込み品にも現在の品目マスタの色を使う。
        $ids = $trips->flatMap(fn ($trip) => $trip->members->flatMap(fn ($member) => array_column($member->supplies ?? [], 'item_id')))->unique();
        $grades = $ids->isEmpty() ? collect() : Item::whereIntegerInRaw('id', $ids)->pluck('rarity', 'id');

        return $trips->map(fn ($trip) => $this->describe($trip, $owner, $grades))->values();
    }

    /** 帰路の計算用に保存した各マスの補正値は公開しない。 */
    private function visibleRoute(?array $route): ?array
    {
        unset($route['out']['segments'], $route['back']['segments']);

        return $route;
    }

    private function describe(HarvestExpedition $t, int $ownerId, Collection $grades): array
    {
        return [
            'id' => $t->id, 'title' => $t->title, 'state' => $t->state, 'mode' => $t->mode,
            'origin' => $t->origin->hex_id, 'target' => $t->target->hex_id, 'destination' => $t->target->display_name,
            'recruiting' => $t->mode === 'group' && in_array($t->state, ['waiting', 'outbound'], true) && $t->harvest_at?->isFuture() && $t->members->count() < HarvestExpedition::MAX_MEMBERS,
            'can_cancel' => $t->state === 'waiting' && ! $t->members->contains(fn ($m) => $m->departed_at !== null),
            'next_at' => $t->next_at, 'departed_at' => $t->departed_at, 'harvest_at' => $t->harvest_at, 'return_at' => $t->return_at,
            'harvest_seconds' => $t->harvest_seconds, 'return_departure_at' => $t->returnDepartureAt(),
            'unread' => $t->members->contains(fn ($m) => $m->user_id === $ownerId && ($m->settled_at || $t->state === 'done') && $m->result_read_at === null),
            'route' => in_array($t->state, ['outbound', 'returning']) && $t->members->contains('user_id', $ownerId) ? $this->visibleRoute($t->route) : null,
            'members' => $t->members->map(fn ($m) => ['id' => $m->character_id, 'name' => $m->fairy->name, 'owner' => $m->owner->name,
                'awaiting_host' => $m->departed_at !== null && $m->arrives_at?->lte(now()) && in_array($t->state, ['waiting', 'outbound'], true),
                'departed_at' => $m->departed_at, 'arrives_at' => $m->arrives_at, 'returns_at' => $m->returns_at, 'settled_at' => $m->settled_at,
                'route' => $m->user_id === $ownerId && ! $m->settled_at && $t->state !== 'done' ? $this->visibleRoute($m->route) : null,
                'mine' => $m->user_id === $ownerId, 'host' => $m->host, 'level' => $m->level, 'specialty' => $m->specialty,
                'supplies' => array_map(fn ($s) => array_merge($s, ['rarity' => $grades->get($s['item_id'], 'normal')]), $m->supplies ?? [])] + ($m->user_id === $ownerId && ($t->state === 'done' || $m->settled_at)
                    ? ['rewards' => $m->rewards, 'exp' => $m->exp, 'unloaded_at_return' => $m->unloaded_at_return] : [])),
        ];
    }

    public function options(Request $request, Village $village, ExpeditionClock $clock, ExpeditionBooking $booking, CharacterBag $bags, HarvestDropCalculator $drops)
    {
        $clock->settle();
        $owner = $request->user();
        CharacterArrivals::settle($owner->id);
        $fairies = $owner->characters()->whereNotNull('specialty')->whereNull('destination_village_id')
            ->with('stayVillage:id,hex_id')->orderBy('id')->get();
        $group = null;
        if ($request->filled('join')) {
            $group = HarvestExpedition::whereKey($request->integer('join'))->where('mode', 'group')
                ->whereIn('state', ['waiting','outbound'])->where('harvest_at', '>', now())->has('members', '<', HarvestExpedition::MAX_MEMBERS)
                ->where('target_id', $village->id)->firstOrFail();
            $fairies = $fairies->where('village_id', '!=', $village->id);
        }
        // 遠征中の妖精は一覧に残す。選べない妖精の経路・装備効果は計算しない。
        // ボスへの派遣と並行できるのは別の妖精だけ。
        [$busy, $fairies] = $fairies->partition(fn ($fairy) => $fairy->boss_sortie_id !== null || $fairy->harvest_expedition_id !== null);
        $otherMembers = $group ? ExpeditionRules::party($group->members) : collect();
        // 出発前の見込みは選択者の現在の所属村で一度だけ照合。実抽選は出発時の所属村を使う。
        // 移動は進入先ごと、収穫は目的地だけ。同じ周辺6マスの照会を使い回す。
        $bonuses = TravelBonuses::forOwner($owner->id, $owner->village_id);
        $terrainBonus = $bonuses->terrainPercents[$village->terrain_code] ?? 0;
        $routes = $village->terrain?->harvestSlots()->count() === 7 ? $booking->journeys($village, $fairies->pluck('village_id')->unique()->all(), $bonuses) : [];
        $options = [];
        $fullFairies = [];
        $outOfRange = [];
        // 妖精ごとの駐屯地が異なっても参照する精霊樹は本人の所属村の1本。
        $treeLevel = $owner->village?->level ?? 0;
        foreach ($fairies as $fairy) {
            $legs = $routes[$fairy->village_id] ?? null;
            if (! $legs) {
                continue;
            }
            $candidate = ['id' => $fairy->id, 'name' => $fairy->name, 'level' => $fairy->level,
                'specialty' => $fairy->specialty->value, 'origin' => $fairy->stayVillage->hex_id,
                'steps' => $legs['out']['steps']];
            $effects = WeaponEffects::active($fairy);
            // 候補を選ぶ段階で、本人の駐屯地から届かない狩場を除外する。
            $range = FairyRange::limit($fairy->level, $effects, true, $treeLevel);
            if ($legs['out']['distance'] > $range) {
                $outOfRange[] = $candidate + ['distance' => $legs['out']['distance'], 'range' => $range];
                continue;
            }
            $candidate += ['distance' => $legs['out']['distance'], 'range' => $range];
            $bag = $bags->bagLoad($fairy, $effects);
            if ($bag['full']) {
                $fullFairies[] = $candidate + ['bag' => ['weight' => $bag['weight'], 'capacity' => $bag['capacity']]];
                continue;
            }
            $party = $otherMembers->concat([['level' => $fairy->level, 'specialty' => $fairy->specialty->value, 'speed' => ExpeditionRules::speed($effects)]]);
            $seconds = fn ($leg) => ExpeditionRules::partySeconds($legs[$leg], $party);
            $out = $seconds('out');
            if ($group && now()->startOfSecond()->addSeconds($out)->gt($group->harvest_at)) {
                continue;
            }
            // 本人が持ち寄る効果と、参加した場合の編成全体の効果を分けて返す。
            $gatheringBonus = ExpeditionRules::partyBonus($party, CharacterSpecialty::Gathering);
            $options[] = $candidate + ['out' => $out, 'back' => $seconds('back'),
                'specialty_bonus_percent' => ExpeditionRules::specialtyBonus($fairy->level),
                'hunting_bonus_percent' => ExpeditionRules::partyBonus($party, CharacterSpecialty::Hunting),
                'gathering_bonus_percent' => $gatheringBonus,
                'drop_rates' => $drops->percentages($fairy, $gatheringBonus, $terrainBonus)];
        }

        return ['destination' => $village->display_name, 'fairies' => collect($options)->sortBy('steps')->values(),
            'terrain_name' => $village->terrain?->name, 'terrain_bonus_percent' => $terrainBonus,
            'full_fairies' => $fullFairies,
            'out_of_range' => $outOfRange,
            'busy_fairies' => $busy->values()->map(fn ($fairy) => ['id' => $fairy->id, 'name' => $fairy->name,
                'specialty' => $fairy->specialty->value, 'level' => $fairy->level]),
            'solo_preparation_seconds' => config('harvest.solo_preparation_seconds'),
            'harvest_seconds' => $group ? min($group->members->min('stay_seconds') ?? $group->harvest_seconds, $village->terrain->harvest_seconds) : $village->terrain?->harvest_seconds,
            'inventory' => ExpeditionSupplies::inventory($owner->id)];
    }

    /** 募集が一覧から消えた時だけ、出発と解散を区別する。獲得品や参加者情報は返さない。 */
    public function state(Request $request, int $id, ExpeditionClock $clock)
    {
        $clock->settle();
        $owner = $request->user();
        $trip = HarvestExpedition::whereKey($id)->where(function ($q) use ($owner) {
            $q->whereIn('id', HarvestExpeditionMember::select('expedition_id')->where('user_id', $owner->id))
                ->orWhere('mode', 'group');
        })->firstOrFail(['state']);

        return ['state' => $trip->state];
    }

    private function input(Request $r, bool $create): array
    {
        return $r->validate(['reference' => 'required|uuid', 'character_id' => 'required|integer|min:1',
            'supplies' => 'sometimes|array|list|max:4', 'supplies.*.item_id' => 'required|integer|distinct|min:1',
            'supplies.*.quantity' => 'required|integer|between:1,3'] + ($create
                ? ['mode' => 'required|in:solo,group', 'title' => 'nullable|string|max:30', 'minutes' => 'sometimes|integer|in:1,3,5,10,15,30'] : []));
    }

    public function create(Request $r, Village $village, ExpeditionBooking $booking, ExpeditionClock $clock)
    {
        $clock->settle();
        CharacterArrivals::settle($r->user()->id);

        return ['id' => $booking->book($r->user(), $this->input($r, true), $village, null)];
    }

    public function join(Request $r, int $id, ExpeditionBooking $booking, ExpeditionClock $clock)
    {
        $clock->settle();
        CharacterArrivals::settle($r->user()->id);

        return ['id' => $booking->book($r->user(), $this->input($r, false), null, $id)];
    }

    public function update(Request $r, int $id, int $fairy, ExpeditionBooking $booking)
    {
        $data = $r->validate(['supplies' => 'present|array|list|max:4', 'supplies.*.item_id' => 'required|integer|min:1|distinct',
            'supplies.*.quantity' => 'required|integer|between:1,3']);
        $booking->updateSupplies($r->user(), $id, $fairy, $data['supplies']);

        return response()->noContent();
    }

    public function leave(Request $r, int $id, int $fairy, ExpeditionBooking $booking)
    {
        $booking->leave($r->user(), $id, $fairy);

        return response()->noContent();
    }
}

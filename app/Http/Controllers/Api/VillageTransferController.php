<?php

namespace App\Http\Controllers\Api;

use App\Events\ChatRoomsChanged;
use App\Events\ExperienceUpdated;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Village;
use App\Services\CharacterArrivals;
use App\Services\ExpeditionRules;
use App\Services\TravelBonuses;
use App\Services\VillageTravelRoutes;
use App\Services\VillageFounding;
use App\Services\VillageSuccession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class VillageTransferController extends Controller
{
    /** 他村の候補や貢献度を取得できないよう、本人の現在の所属から引く。 */
    public function successors(Request $request): JsonResponse
    {
        return response()->json(VillageSuccession::preview($request->user()->fresh()));
    }

    public function preview(Request $request, Village $village): JsonResponse
    {
        $user = $request->user()->fresh();
        $founding = $village->center_village_id === null;
        $this->checkEligibility($user, $village, now(), $founding);
        // 定時処理の遅れで、帰着時刻を過ぎた妖精が移籍確認を止めないようにする。
        $away = $user->characters()->get(['harvest_expedition_id', 'boss_sortie_id']);
        if ($away->whereNotNull('harvest_expedition_id')->isNotEmpty()) {
            app(\App\Services\ExpeditionClock::class)->settle();
        }
        foreach ($away->pluck('boss_sortie_id')->filter() as $sortie) {
            app(\App\Services\Bosses\Settlement::class)->arrive($sortie, now()->timestamp);
        }
        CharacterArrivals::settle($user->id);
        $this->checkParty($user, $user->characters()->get());
        $leg = $this->journey($user, $village);
        // 空き地なら、初回開村と同じ7マスと地形ボーナスを確認してから移籍する。
        $land = $founding ? VillageFounding::preview($village) : null;

        return response()->json([
            'seconds' => $leg['seconds'], 'path' => $leg['path'],
            'origin_id' => $user->village_id,
            'previous_transfer' => $user->village_transfer_token,
            'cooldown_hours' => config('village.transfer_cooldown_hours'),
            // 既存村へ移籍する場合だけ、確認時点の募集文を読む。移籍の条件には使わない。
            ...($land ? ['founding_version' => $land['version'], 'bonus_terrains' => $land['bonus_terrains']]
                : $village->recruitmentDetails()),
        ]);
    }

    public function store(Request $request, Village $village, InitialDataController $initialData): JsonResponse
    {
        $input = $request->validate([
            'origin_id' => ['required', 'integer'], 'previous_transfer' => ['present', 'nullable', 'uuid'],
            'reference' => ['required', 'uuid'], 'cooldown_hours' => ['required', 'integer', 'min:0'],
            'successor_id' => ['nullable', 'integer', 'min:1'],
            'founding_version' => ['sometimes', 'string', 'size:64'],
            'seconds' => ['required', 'integer', 'min:1'],
            'path' => ['required', 'array', 'list', 'min:2'],
        ]);
        DB::transaction(function () use ($request, $village, $input) {
            $owner = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            if ($owner->village_transfer_token === $input['reference']) {
                abort_unless($owner->village_id === $village->id, 409, '別の移籍操作の受付番号です。');
                return;
            }
            abort_if($owner->village_id !== (int) $input['origin_id'] || $owner->village_transfer_token !== $input['previous_transfer'],
                409, '所属村が変わりました。村を選び直してください。');
            $hours = config('village.transfer_cooldown_hours');
            abort_if($hours !== (int) $input['cooldown_hours'], 409, '待機期間が変わりました。もう一度確認してください。');
            // 双方向の移籍でも村を取る順序をそろえ、退村時の引き継ぎと移籍先への所属を一緒に確定する。
            // 開村の場合は移籍元だけを先に取り、候補地7マスは claim 内で主キー順にロックする。
            $founding = isset($input['founding_version']);
            $villages = Village::with(['terrain' => fn ($q) => $q->sharedLock()])
                ->whereKey($founding ? [$owner->village_id] : [$owner->village_id, $village->id])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $target = $founding ? $village : $villages->get($village->id);
            abort_unless($target && $villages->has($owner->village_id), 409, '村の状態が変わりました。選び直してください。');
            $at = now()->startOfSecond();
            $this->checkEligibility($owner, $target, $at, $founding);

            // 移籍時刻までに到着済みの妖精は旧村で先に確定。未来の移動先・荷物には触れない。
            if ($owner->characters()->whereNotNull('harvest_expedition_id')->exists()) {
                app(\App\Services\ExpeditionClock::class)->settle();
            }
            CharacterArrivals::settleForOwner($owner, $at);
            // 移籍前の回復率を、移籍後の経過時間に適用しない。
            app(\App\Services\Bosses\Settlement::class)->beforeTransfer($owner, $at->timestamp);
            // 駐屯・遠征・討伐の予約と競合しても全員が揃ったときだけ出発する。
            $party = $owner->characters()->orderBy('id')->lockForUpdate()->get();
            $this->checkParty($owner, $party);
            $leg = $this->journey($owner, $target);
            abort_if($leg['seconds'] !== (int) $input['seconds'] || $leg['path'] !== $input['path'],
                409, '移動時間か経路が変わりました。条件を再確認してください。');
            if ($founding) {
                // 他の人が開村済みなら中止する。本人が確認していない既存村への移籍に切り替えない。
                $target = VillageFounding::claim($owner, $target, $input['founding_version'], $at);
            }
            VillageSuccession::handOver($owner, $villages->get($owner->village_id), $input['successor_id'] ?? null);
            // 同じ経路・到着時刻で全員を移動状態にし、通常の到着処理でまとめて駐屯・荷下ろしする。
            $arrival = $at->copy()->addSeconds($leg['seconds']);
            $track = ['path' => $leg['path'], 'offsets' => $leg['offsets'] ?? null];
            foreach ($party as $fairy) {
                \App\Services\Bosses\FairyHealth::pause($fairy, $owner->village_id, $at->timestamp);
                $fairy->destination_village_id = $target->id;
                $fairy->stationed_at = null;
                $fairy->travel_path = $track + ['transfer' => true];
                $fairy->departed_at = $at;
                $fairy->arrives_at = $arrival;
                $fairy->save();
            }
            $owner->village_journey = $track + ['start' => $at->timestamp, 'end' => $arrival->timestamp];
            $owner->enterVillage($target, $at);
            $owner->village_transfer_available_at = $hours ? $at->copy()->addHours($hours) : null;
            $owner->village_transfer_token = $input['reference'];
            $owner->save();
            // 他端末も所属村のゲージ・チャットを更新する。通知は取引の確定後に届く。
            event(new ExperienceUpdated('progress.user.'.$owner->id));
            ChatRoomsChanged::notify($owner->id);
        }, 3);

        return $initialData($request);
    }

    /** 出発時の旧所属村で経路を見積もる。妖精個別の速度・装備・駐屯範囲は使わない。 */
    private function journey(User $owner, Village $target): array
    {
        $route = app(VillageTravelRoutes::class)->toDestination($target->id, [$owner->village_id],
            bonuses: TravelBonuses::forOwner($owner->id, $owner->village_id))[$owner->village_id] ?? null;
        abort_unless($route, 422, '移籍先まで通行できる経路がありません。');
        $leg = ExpeditionRules::timeLeg($route, 1, 0);
        $leg['seconds'] = max(1, $leg['seconds']);
        return $leg;
    }

    private function checkParty(User $owner, iterable $party): void
    {
        abort_if($owner->activeJourney(), 409, '移籍先まで移動中です。');
        foreach ($party as $fairy) {
            abort_if(!$fairy->specialty || $fairy->village_id !== $owner->village_id || $fairy->destination_village_id
                || $fairy->boss_sortie_id || $fairy->harvest_expedition_id, 409,
                '移籍には全員の集合が必要です。妖精の作成を済ませ、全員を所属村で待機させてください。');
        }
    }

    private function checkEligibility(User $user, Village $target, Carbon $at, bool $founding): void
    {
        abort_if(!$user->village_id, 409, '先に初回入村を完了してください。');
        abort_if($user->village_id === $target->id, 409, 'すでにこの村に所属しています。');
        if (! $founding) {
            abort_unless($target->hasSpiritTree(), 422, 'この村には移籍できません。');
        }
        $until = $user->village_transfer_available_at;
        if ($until && $until->gt($at)) {
            $minutes = (int) ceil($at->diffInSeconds($until) / 60);
            $days = intdiv($minutes, 1440);
            $hours = intdiv($minutes % 1440, 60);
            $minutes %= 60;
            $remaining = ($days ? $days.'日' : '').($hours ? $hours.'時間' : '').($minutes ? $minutes.'分' : '');
            abort(409, '移動できません。あと'.$remaining.'滞在する必要があります。');
        }
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Events\ExperienceUpdated;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Village;
use App\Services\CharacterArrivals;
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
        $this->checkEligibility($user, $village, now());

        return response()->json([
            'origin_id' => $user->village_id,
            'previous_transfer' => $user->village_transfer_token,
            'cooldown_hours' => config('village.transfer_cooldown_hours'),
        ]);
    }

    public function store(Request $request, Village $village, InitialDataController $initialData): JsonResponse
    {
        $input = $request->validate([
            'origin_id' => ['required', 'integer'], 'previous_transfer' => ['present', 'nullable', 'uuid'],
            'reference' => ['required', 'uuid'], 'cooldown_hours' => ['required', 'integer', 'min:0'],
            'successor_id' => ['nullable', 'integer', 'min:1'],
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
            $villages = Village::with(['terrain' => fn ($q) => $q->sharedLock()])
                ->whereKey([$owner->village_id, $village->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $target = $villages->get($village->id);
            abort_unless($target && $villages->has($owner->village_id), 409, '村の状態が変わりました。選び直してください。');
            $at = now();
            $this->checkEligibility($owner, $target, $at);

            // 移籍時刻までに到着済みの妖精は旧村で先に確定。未来の移動先・荷物には触れない。
            if ($owner->characters()->whereNotNull('harvest_expedition_id')->exists()) {
                app(\App\Services\ExpeditionClock::class)->settle();
            }
            CharacterArrivals::settleForOwner($owner, $at);
            // 移籍前の回復率を、移籍後の経過時間に適用しない。
            foreach ($owner->characters()->lockForUpdate()->get() as $fairy) {
                if ($fairy->hp_since !== null) {
                    \App\Services\Bosses\FairyHealth::pause($fairy, $owner->village_id, $at->timestamp);
                    \App\Services\Bosses\FairyHealth::resume($fairy, $at->timestamp);
                    $fairy->save();
                }
            }
            VillageSuccession::handOver($owner, $villages->get($owner->village_id), $input['successor_id'] ?? null);
            $owner->enterVillage($target, $at);
            $owner->village_transfer_available_at = $hours ? $at->copy()->addHours($hours) : null;
            $owner->village_transfer_token = $input['reference'];
            $owner->save();
            // 他端末も所属村のゲージ・チャットを更新する。通知は取引の確定後に届く。
            event(new ExperienceUpdated('progress.user.'.$owner->id));
        }, 3);

        return $initialData($request);
    }

    private function checkEligibility(User $user, Village $target, Carbon $at): void
    {
        abort_if(!$user->village_id, 409, '先に初回入村を完了してください。');
        abort_if($user->village_id === $target->id, 409, 'すでにこの村に所属しています。');
        abort_unless($target->hasSpiritTree(), 422, 'この村には移籍できません。');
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

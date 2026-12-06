<?php

namespace App\Http\Controllers\Api;

use App\Events\ExperienceUpdated;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Village;
use App\Services\CharacterArrivals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class VillageTransferController extends Controller
{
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
            $target = Village::with(['terrain' => fn ($q) => $q->sharedLock()])->sharedLock()->findOrFail($village->id);
            $at = now();
            $this->checkEligibility($owner, $target, $at);

            // 移籍時刻までに到着済みの妖精は旧村で先に確定。未来の移動先・荷物には触れない。
            if ($owner->characters()->whereNotNull('harvest_expedition_id')->exists()) {
                app(\App\Services\ExpeditionClock::class)->settle();
            }
            CharacterArrivals::settleForOwner($owner, $at);
            $owner->village_id = $target->id;
            $owner->village_joined_at = $at;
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

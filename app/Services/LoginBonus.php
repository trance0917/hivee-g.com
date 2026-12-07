<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class LoginBonus
{
    public function claim(int $owner): array
    {
        return DB::transaction(function () use ($owner) {
            User::query()->lockForUpdate()->findOrFail($owner);
            $now = CarbonImmutable::now('Asia/Tokyo');
            $today = $now->toDateString();
            $claims = DB::table('login_bonus_claims')->where('user_id', $owner);
            $last = $claims->orderByDesc('login_date')->first();
            if ($last && $last->login_date === $today) {
                $day = (int) $last->streak_day;
                $rewards = json_decode($last->rewards, true, flags: JSON_THROW_ON_ERROR);
            } else {
                $day = $last && $last->login_date === $now->subDay()->toDateString() ? $last->streak_day + 1 : 1;
                $rewards = $this->rewardsFor($day);
                foreach ($rewards as $reward) {
                    WarehouseStock::change($owner, $reward->id, $reward->quantity);
                }
                DB::table('login_bonus_claims')->insert(['user_id' => $owner, 'login_date' => $today,
                    'streak_day' => $day, 'rewards' => json_encode($rewards, JSON_THROW_ON_ERROR),
                    'granted_at' => $now->setTimezone(config('app.timezone'))]);
            }

            return ['date' => $today, 'day' => $day, 'rewards' => $rewards, 'tomorrow' => $this->rewardsFor($day + 1),
                'server_now' => $now->toIso8601String(), 'next_reset_at' => $now->addDay()->startOfDay()->toIso8601String()];
        }, 3);
    }

    private function rewardsFor(int $day): array
    {
        $rows = DB::table('login_bonus_rewards as r')->join('items as i', 'i.id', '=', 'r.item_id')
            ->join('item_categories as c', 'c.id', '=', 'i.category_id')->whereIn('r.streak_day', [0, $day])
            ->orderBy('r.item_id')->get(['r.streak_day', 'i.id', 'i.code', 'i.name', 'i.rarity', 'c.code as category', 'r.quantity'])
            ->groupBy('streak_day');
        $rewards = $rows->get($day) ?? $rows->get(0);
        abort_unless($rewards, 503, 'ログインボーナスの設定を確認中です。');

        return $rewards->map(function ($reward) {
            unset($reward->streak_day);
            return $reward;
        })->all();
    }
}

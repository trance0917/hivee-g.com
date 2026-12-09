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
            $continuing = $last && $last->login_date === $now->subDay()->toDateString();
            $alreadyClaimed = $last && $last->login_date === $today;
            $day = $alreadyClaimed ? (int) $last->streak_day : ($continuing ? $last->streak_day + 1 : 1);
            $first = intdiv($day - 1, 50) * 50 + 1;
            $schedule = $this->schedule($first, $first + 99);
            if ($alreadyClaimed) {
                $rewards = json_decode($last->rewards, true, flags: JSON_THROW_ON_ERROR);
            } else {
                $rewards = $schedule[$day] ?? $schedule[0] ?? [];
                abort_unless($rewards, 503, 'ログインボーナスの設定を確認中です。');
                foreach ($rewards as $reward) {
                    WarehouseStock::change($owner, $reward->id, $reward->quantity);
                }
                DB::table('login_bonus_claims')->insert(['user_id' => $owner, 'login_date' => $today,
                    'streak_day' => $day, 'rewards' => json_encode($rewards, JSON_THROW_ON_ERROR),
                    'granted_at' => $now->setTimezone(config('app.timezone'))]);
            }

            $history = DB::table('login_bonus_claims')->where('user_id', $owner)
                ->whereBetween('login_date', [$now->subDays($day - $first)->toDateString(), $today])
                ->pluck('rewards', 'streak_day');
            $calendar = [];
            for ($n = $first; $n < $first + 100; $n++) {
                $received = $history->has($n);
                $calendar[] = ['day' => $n, 'received' => $received, 'items' => $received
                    ? json_decode($history[$n], true, flags: JSON_THROW_ON_ERROR) : ($schedule[$n] ?? $schedule[0] ?? [])];
            }

            return ['calendar' => $calendar, 'date' => $today, 'day' => $day, 'rewards' => $rewards, 'tomorrow' => $schedule[$day + 1] ?? $schedule[0] ?? [],
                'server_now' => $now->toIso8601String(), 'next_reset_at' => $now->addDay()->startOfDay()->toIso8601String()];
        }, 3);
    }

    private function schedule(int $first, int $last): array
    {
        $rows = DB::table('login_bonus_rewards as r')->join('items as i', 'i.id', '=', 'r.item_id')
            ->join('item_categories as c', 'c.id', '=', 'i.category_id')
            ->where(fn ($q) => $q->whereBetween('r.streak_day', [$first, $last])->orWhere('r.streak_day', 0))
            ->orderBy('r.item_id')->get(['r.streak_day', 'i.id', 'i.code', 'i.name', 'i.rarity', 'c.code as category', 'r.quantity'])
            ->groupBy('streak_day');
        return $rows->map(fn ($group) => $group->map(function ($reward) {
            unset($reward->streak_day);
            return $reward;
        })->all())->all();
    }
}

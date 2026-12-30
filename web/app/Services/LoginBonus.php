<?php

namespace App\Services;

use App\Models\Item;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class LoginBonus
{
    public const MAX_CHOICES = 5;
    public const MAX_SELECT = 3;

    public function status(int $owner): array
    {
        $status = $this->today($owner, null);
        if ($status['received']) {
            return $status;
        }

        // 表示用の効果はロック解放後に当日の候補だけに付ける。照合用の版・履歴・カレンダーには含めない。
        $items = Item::with('category:id,code')->whereIn('id', array_column($status['items'], 'id'))
            ->get(['id', 'category_id', 'code', 'description'])->keyBy('id');
        LoginBonusEffects::load($items);
        foreach ($status['items'] as $index => $reward) {
            $item = $items->get($reward['id']);
            $status['items'][$index]['effects'] = $item ? LoginBonusEffects::describe($item) : [];
            $status['items'][$index]['description'] = $item?->description;
        }

        return $status;
    }

    /** @param array{date:string, offer_token:string, item_ids:list<int>} $selection */
    public function claim(int $owner, array $selection): array
    {
        return $this->today($owner, $selection);
    }

    private function today(int $owner, ?array $selection): array
    {
        return DB::transaction(function () use ($owner, $selection) {
            // 複数タブの初回表示・OKの連打・倉庫更新を同じユーザー行で直列化する。
            User::query()->lockForUpdate()->findOrFail($owner);
            $now = CarbonImmutable::now('Asia/Tokyo');
            $today = $now->toDateString();
            $last = DB::table('login_bonus_visits')->where('user_id', $owner)->orderByDesc('day')->first();
            if ($selection !== null && ($selection['date'] !== $today || $last?->login_date !== $today)) {
                abort(409, '本日のログインボーナスを開き直してください。');
            }

            // 受取の有無や前回からの経過日数にかかわらず、訪れた日だけ1日ずつ進める。
            $day = (int) ($last?->day ?? 0);
            if ($last?->login_date !== $today) {
                $day++;
                DB::table('login_bonus_visits')->insert([
                    'user_id' => $owner, 'login_date' => $today, 'day' => $day,
                ]);
            }

            $first = intdiv($day - 1, 50) * 50 + 1;
            // 旧明細の連続日数は重複するため、ユーザーと実際の受取日で通算日数に結び直す。
            $history = DB::table('login_bonus_visits as v')
                ->join('login_bonus_claims as c', fn ($join) => $join->on('v.user_id', '=', 'c.user_id')
                    ->on('v.login_date', '=', 'c.login_date'))
                ->where('v.user_id', $owner)->whereBetween('v.day', [$first, $day])
                ->pluck('c.rewards', 'v.day')
                ->map(fn ($json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR));

            $schedule = $this->schedule($first, $first + 99);
            $token = null;
            if (!$history->has($day)) {
                // 確定時は管理画面での変更と競合しないよう当日と既定の設定だけを再読込する。
                $current = $selection === null ? $schedule : $this->schedule($day, $day, true);
                $offer = $current[$day] ?? $current[0] ?? null;
                abort_unless($offer && count($offer['items']) <= self::MAX_CHOICES
                    && $offer['select_count'] >= 1 && $offer['select_count'] <= min(count($offer['items']), self::MAX_SELECT),
                    503, 'ログインボーナスの設定を確認中です。');

                // 日付・対象者・候補・数量・選択数のどれかが変わったら選び直してもらう。
                $token = hash('sha256', json_encode([$owner, $today, $day, $offer], JSON_THROW_ON_ERROR));
                if ($selection !== null) {
                    abort_unless(hash_equals($token, $selection['offer_token']), 409,
                        '報酬の設定が変わりました。もう一度選んでください。');
                    $history[$day] = $this->grant($owner, $day, $now, $offer, $selection['item_ids']);
                    $token = null;
                }
            }

            $calendar = [];
            for ($n = $first; $n < $first + 100; $n++) {
                $received = $history->has($n);
                if ($received) {
                    $entry = ['items' => $history[$n], 'select_count' => count($history[$n])];
                } else {
                    // 過ぎた日の未受取欄に、変更後の候補や「受領」を表示しない。
                    $entry = $n < $day ? null : ($schedule[$n] ?? $schedule[0] ?? null);
                }
                $calendar[] = ['day' => $n, 'received' => $received] + ($entry ?? ['items' => [], 'select_count' => 0]);
            }

            $index = $day - $first;
            return $calendar[$index] + [
                'calendar' => $calendar, 'date' => $today, 'offer_token' => $token,
                'rewards' => $history[$day] ?? [], 'tomorrow' => $calendar[$index + 1]['items'],
                'server_now' => $now->toIso8601String(),
                'next_reset_at' => $now->addDay()->startOfDay()->toIso8601String(),
            ];
        }, 3);
    }

    /** ユーザーをロックしたトランザクション内で、選んだ品だけを倉庫と履歴に同時反映する。 */
    private function grant(int $owner, int $day, CarbonImmutable $now, array $offer, array $ids): array
    {
        $count = $offer['select_count'];
        $rewards = array_values(array_filter($offer['items'], fn ($item) => in_array($item['id'], $ids, true)));
        if (count($ids) !== $count || count($rewards) !== $count) {
            throw ValidationException::withMessages(['item_ids' => "本日の候補から異なる{$count}種類を選んでください。"]);
        }

        foreach ($rewards as $reward) {
            WarehouseStock::change($owner, $reward['id'], $reward['quantity']);
        }
        DB::table('login_bonus_claims')->insert([
            'user_id' => $owner, 'login_date' => $now->toDateString(), 'streak_day' => $day,
            'rewards' => json_encode($rewards, JSON_THROW_ON_ERROR),
            'granted_at' => $now->setTimezone(config('app.timezone')),
        ]);

        return $rewards;
    }

    private function schedule(int $first, int $last, bool $lock = false): array
    {
        // 日別設定と候補は一つのクエリで取得し、並び順を固定して提示内容を照合する。
        $rows = DB::table('login_bonus_days as d')
            ->join('login_bonus_rewards as r', 'r.streak_day', '=', 'd.streak_day')
            ->join('items as i', 'i.id', '=', 'r.item_id')
            ->join('item_categories as c', 'c.id', '=', 'i.category_id')
            ->where(fn ($q) => $q->whereBetween('d.streak_day', [$first, $last])->orWhere('d.streak_day', 0))
            ->when($lock, fn ($q) => $q->sharedLock())
            ->orderBy('d.streak_day')->orderBy('r.item_id')
            ->get(['d.streak_day', 'd.select_count', 'i.id', 'i.code', 'i.name', 'i.rarity', 'c.code as category', 'r.quantity']);

        $schedule = [];
        foreach ($rows as $row) {
            $schedule[$row->streak_day]['select_count'] = (int) $row->select_count;
            $schedule[$row->streak_day]['items'][] = [
                'id' => (int) $row->id, 'code' => $row->code, 'name' => $row->name, 'rarity' => $row->rarity,
                'category' => $row->category, 'quantity' => (int) $row->quantity,
            ];
        }

        return $schedule;
    }
}

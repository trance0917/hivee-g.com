<?php

namespace App\Services\Bosses;

use App\Models\BossEvent;
use App\Models\BossSortie;
use Illuminate\Support\Facades\DB;

final class Battle
{
    public static function draws(int $damage, int $max): int
    {
        return count(array_filter([1, 3, 7, 15, 25], fn ($n) => $damage * 100 >= $max * $n));
    }

    // 1開催・1定刻だけをロックする。途中停止なら戦闘記録、HP、次回予定が一緒に戻る。
    public function tick(int $id, int $now): void
    {
        DB::transaction(function () use ($id, $now) {
            // 開発環境のMySQL 5.7でも動く行ロックで最終確認する。
            $event = BossEvent::whereKey($id)->where('next_at', '<=', $now)->lockForUpdate()->first();
            if (! $event) {
                return;
            }
            $at = $event->next_at;
            $party = BossSortie::where('event_id', $id)->whereNull('returns_at')->orderBy('arrives_at')->orderBy('id')->lockForUpdate()->get();
            $ready = $party->where('arrives_at', '<=', $at);
            $before = $event->hp;
            $killer = null;
            // 終了時刻が定刻とずれた場合、臨時の戦闘を増やさない。
            if ($ready->isNotEmpty() && ($at - $event->starts_at) % $event->period === 0) {
                // 多人数・多段攻撃でも各妖精のJSON展開は1回。巡回中にORMの変換を挟まない。
                $log = [];
                $remaining = $before;
                $exp = $event->rules['exp'];
                $limit = $ready->max('hit_limit');
                foreach ($ready as $s) {
                    $stats = $s->stats;
                    $log[$s->id] = (object) ['time' => $at, 'hits' => 0, 'damage' => 0, 'limit' => $s->hit_limit,
                        'hp' => $s->hp, 'hit' => $stats['hit'], 'taken' => $stats['taken']];
                }
                for ($turn = 0; $turn < $limit && $remaining; $turn++) {
                    foreach ($log as $sid => $row) {
                        if (! $row->hp || $turn >= $row->limit) {
                            continue;
                        }
                        $hit = min($row->hit, $remaining);
                        $row->hits++;
                        $row->damage += $hit;
                        $remaining -= $hit;
                        if (! $remaining) {
                            $killer = $sid;
                            break;
                        }
                        $row->hp = max(0, $row->hp - $row->taken);
                    }
                }
                $event->hp = $remaining;
                foreach ($ready as $s) {
                    $row = $log[$s->id];
                    $s->damage += $row->damage;
                    $s->xp += $exp * $row->hits;
                    $s->hp = $row->hp;
                    if (! $row->hp) {
                        $s->lost = random_int(0, 1) === 1;
                        $s->retreat($at, 'defeat');
                    }
                    $s->last_round = (array) $row;
                    $s->revision++;
                }
                DB::table('boss_rounds')->insert(['event_id' => $id, 'scheduled_at' => $at, 'result' => json_encode(compact('before', 'killer', 'log'), JSON_THROW_ON_ERROR)]);
            }
            if (! $event->hp || $at === $event->ends_at) {
                $event->ended_at = $at;
                $event->next_at = null;
                foreach ($party as $s) {
                    if (! $s->returns_at) {
                        $s->retreat($at, $event->hp ? 'timeout' : 'victory');
                    }
                }
                // 先に帰った人も含む。倉庫更新・通知はユーザー別に分離する。
                DB::table('boss_payouts')->insertUsing(['event_id', 'user_id'], DB::table('boss_sorties')->where('event_id', $id)->select('event_id', 'user_id')->distinct());
                // 期限は実際の配信時刻でなく戦闘の終了時刻から数え、案内も参加者の部屋にだけ流す。
                $until = now()->setTimestamp($at + BossChat::GRACE_SECONDS)->timezone('Asia/Tokyo')->format('n月j日 H:i');
                BossChat::record($id, $at, "討伐が終了しました。6時間後の{$until}（日本時間）に閉室します。以降は閲覧・送信できません。");
            } else {
                // 遅延復旧でも誰も到着していない回はまとめて飛ばす。未来の回は飛ばさない。
                $earliest = $party->whereNull('returns_at')->min('arrives_at') ?? ($now + 1);
                $steps = max(1, (int) ceil((min($now + 1, $earliest) - $at) / $event->period));
                $event->next_at = min($event->ends_at, $at + $steps * $event->period);
            }
            // 攻撃回数には依存しない一括更新。既存行をロック済み。
            foreach ($party->filter(fn ($s) => $s->isDirty())->chunk(100) as $batch) {
                // 討伐・戦闘不能による自動帰還も、手動帰還と同じ折り返し時刻を残す。
                DB::table('boss_sorties')->upsert($batch->map(fn ($s) => $s->getAttributes())->all(), ['id'], ['hp', 'damage', 'xp', 'last_round', 'revision', 'lost', 'reason', 'returns_at', 'stats']);
            }
            $event->save();
        }, 3);
    }
}

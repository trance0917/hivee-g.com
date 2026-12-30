<?php

namespace App\Services\Bosses;

use App\Events\ChatRoomsChanged;
use App\Models\BossEvent;
use App\Models\BossSortie;
use App\Models\Character;
use App\Models\EquipmentInstance;
use App\Models\Notification;
use App\Models\User;
use App\Services\ExperienceService;
use App\Services\WarehouseStock;
use Illuminate\Support\Facades\DB;

final class Settlement
{
    public function __construct(private ExperienceService $exp) {}

    // 旧所属での回復を区切る前に、定時処理を待っている本人の帰着だけを確定する。
    public function beforeTransfer(User $owner, int $at): void
    {
        foreach ($owner->characters()->lockForUpdate()->get() as $fairy) {
            if ($fairy->boss_sortie_id) {
                $this->arrive($fairy->boss_sortie_id, $at);
                $fairy->refresh();
            }
            if ($fairy->hp_since !== null) {
                FairyHealth::pause($fairy, $owner->village_id, $at);
                FairyHealth::resume($fairy, $at);
                $fairy->save();
            }
        }
    }

    // 帰着と成功加算は別の台帳。どちらが先に実行されても単一のユーザー行で直列化。
    public function arrive(int $id, int $now): void
    {
        DB::transaction(function () use ($id, $now) {
            // 移籍処理と同じく所有者を先にロックし、先行精算を再確認する。
            $owner = BossSortie::whereKey($id)->whereNull('settled_at')->where('returns_at', '<=', $now)->value('user_id');
            if (!$owner) {
                return;
            }
            $u = User::withTrashed()->lockForUpdate()->findOrFail($owner);
            $s = BossSortie::whereKey($id)->where('user_id', $owner)->whereNull('settled_at')->where('returns_at', '<=', $now)->lockForUpdate()->first();
            if (! $s) {
                return;
            }
            $f = Character::where('user_id', $u->id)->where('boss_sortie_id', $id)->lockForUpdate()->findOrFail($s->character_id);
            if (! $s->damage) {
                foreach ($s->stats['items'] as $item) {
                    WarehouseStock::change($u->id, $item, 1);
                }
            }
            if ($s->lost) {
                DB::table('character_items')->where('character_id', $f->id)->delete();
                EquipmentInstance::where('user_id', $u->id)->where('carrier_id', $f->id)->whereNull('equipment_id')->delete();
            }
            $f->stationed_at = now()->setTimestamp($s->returns_at);
            // 戦闘不能による荷物の喪失を先に確定し、残った荷物だけを所属村へ戻す。
            if ($f->station_lost && $u->village_id) {
                $f->village_id = $u->village_id;
                $f->station_lost = false;
                WarehouseStock::unload($u->id, $f->id);
            }
            $f->boss_sortie_id = null;
            // 先に成功EXPでレベルアップしていた場合は満タンにする。
            $f->hp_units = $f->level > $s->stats['level'] ? null : min(FairyHealth::max($f), $s->hp) * 100;
            FairyHealth::resume($f, $s->returns_at);
            $f->hp_revision++;
            $f->save();
            if ($s->xp) {
                $this->exp->awardOnce($f, 'boss_return', $s->id, $s->xp);
            }
            $s->settled_at = $now;
            $s->save();
            // 討伐の会話は帰還後も残り、帰着先の広場には再び参加できる。
            ChatRoomsChanged::notify($u->id);
        }, 3);
    }

    public function pay(int $id): void
    {
        DB::transaction(function () use ($id) {
            $p = DB::table('boss_payouts')->where('id', $id)->whereNull('paid_at')->lockForUpdate()->first();
            if (! $p) {
                return;
            }
            $event = BossEvent::findOrFail($p->event_id);
            $u = User::withTrashed()->lockForUpdate()->findOrFail($p->user_id);
            $rules = $event->rules;
            $party = BossSortie::where('event_id', $event->id)->where('user_id', $u->id)->where('damage', '>', 0)->orderBy('id')->get();
            $rewards = [];
            // 同じ人の複数回抽選でも、各列の百分率から口数への変換は一度だけ。
            // 各派遣に同じ個人補正が保存されているため、与ダメージのある最初の派遣から取得できる。
            $weights = RewardRates::forParticipant($rules, $party->first()?->stats['terrain_bonus_percent'] ?? 0);
            $groups = RewardRates::groups($rules);
            $roll = function (int $pool, ?int $character = null) use (&$rewards, $groups, $weights) {
                $i = RewardRates::indexForRoll($weights[$pool], random_int(1, array_sum($weights[$pool])));
                // 参加と貢献は同じ表を使い、討伐時の1個は独立した表から選ぶ。
                $rewards[] = $groups[$pool === 2 ? 1 : 0][$i] + compact('pool', 'character');
            };
            foreach ($party->groupBy('character_id') as $cid => $trips) {
                $roll(0, $cid);
                if (! $event->hp && ($bonus = intdiv($trips->sum('xp'), 5)) > 0) {
                    $this->exp->awardOnce(Character::findOrFail($cid), 'boss_win', $event->id, $bonus);
                }
            }
            $draws = $event->hp ? 0 : Battle::draws($party->sum('damage'), $rules['hp']);
            for ($i = 0; $i < $draws; $i++) {
                $roll(1);
            }
            if ($draws) {
                $roll(2);
            }
            $names = [];
            foreach (collect($rewards)->groupBy('id') as $item => $rows) {
                WarehouseStock::change($u->id, $item, $rows->count());
                $names[] = $rows->first()['name'].'×'.$rows->count();
            }
            if (! $u->trashed()) {
                Notification::recordBoss($u, $event, $names);
            }
            DB::table('boss_payouts')->where('id', $id)->update(['paid_at' => now()->timestamp, 'rewards' => json_encode($rewards, JSON_THROW_ON_ERROR)]);
        }, 3);
    }
}

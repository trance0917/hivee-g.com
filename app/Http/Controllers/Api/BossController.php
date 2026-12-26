<?php

namespace App\Http\Controllers\Api;

use App\Models\BossEvent;
use App\Models\BossSortie;
use App\Models\ChatBan;
use App\Models\User;
use App\Services\Bosses\ActiveBosses;
use App\Services\Bosses\Battle;
use App\Services\Bosses\Dispatch;
use App\Services\Bosses\RewardRates;
use App\Services\ChatMutes;
use App\Services\TerrainDropBonus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class BossController
{
    public function __construct(private Dispatch $dispatch) {}

    // 本人・出現・時間枠への署名。別人や次の出現には転用できない。
    private function ticket(int $user, int $event, int $window): string
    {
        return hash_hmac('sha256', "boss:$user:$event:$window", config('app.key'));
    }

    private function mine(Request $r, int $event)
    {
        return BossSortie::where('event_id', $event)->where('user_id', $r->user()->id);
    }

    private function access(Request $r, BossEvent $event): void
    {
        if ($this->mine($r, $event->id)->exists()) {
            return;
        }
        $now = now()->timestamp;
        abort_if($event->visible_at > $now || $event->ended_at || $now >= $event->ends_at, 404);
        $w = intdiv($now, 900);
        foreach ([$w, $w - 1] as $bucket) {
            if (hash_equals($this->ticket($r->user()->id, $event->id, $bucket), (string) $r->header('X-Boss-Ticket'))) {
                return;
            }
        }
        abort(403, '地図でボスを選び直してください。');
    }

    public function map(Request $r): array
    {
        $d = $r->validate(['south' => 'required|numeric|between:-90,90', 'north' => 'required|numeric|between:-90,90',
            'west' => 'required|numeric|between:-180,180', 'east' => 'required|numeric|between:-180,180']);
        // 最小ズームでも表示できる範囲を許容し、全国の全件要求は受け付けない。
        abort_unless($d['north'] > $d['south'] && $d['east'] > $d['west'] && $d['north'] - $d['south'] <= 10 && $d['east'] - $d['west'] <= 14, 422);
        $now = now()->timestamp;
        $events = BossEvent::join('villages as v', 'v.id', '=', 'boss_events.village_id')
            ->whereBetween('v.latitude', [$d['south'], $d['north']])->whereBetween('v.longitude', [$d['west'], $d['east']])
            ->whereNull('ended_at')->where('visible_at', '<=', $now)->where('ends_at', '>', $now)
            ->get(['boss_events.id', 'hp', 'starts_at', 'rules', 'v.latitude', 'v.longitude', 'v.hex_id']);

        return $events->map(fn ($e) => ['id' => $e->id, 'hex' => $e->hex_id, 'lat' => (float) $e->latitude, 'lng' => (float) $e->longitude,
            'hp' => $e->hp, 'max' => $e->rules['hp'], 'name' => $e->rules['name'], 'code' => $e->rules['code'], 'preview' => $now < $e->starts_at,
            'ticket' => $this->ticket($r->user()->id, $e->id, intdiv($now, 900))])->all();
    }

    public function active(): array
    {
        $now = now()->timestamp;
        // 帰還開始時に参加から外す。移動中と現地の両方に妖精がいても同じ人は1人。
        $participants = DB::table('boss_sorties as s')->whereColumn('s.event_id', 'b.id')
            ->whereNull('s.returns_at')->selectRaw('COUNT(DISTINCT s.user_id)');

        // 全国分でも開催中の概要と人数を1回で取得。予告・報酬表・詳細用の署名は一覧に含めない。
        $events = ActiveBosses::query($now)
            ->orderBy('b.ends_at')->orderBy('b.id')
            ->selectSub($participants, 'participants')->get();

        return ['now' => $now, 'events' => $events->map(fn ($e) => ActiveBosses::pin($e) + [
            'code' => $e->code, 'hp' => (int) $e->hp, 'max' => (int) $e->max,
            'starts_at' => $e->starts_at, 'ends_at' => $e->ends_at, 'participants' => (int) $e->participants,
        ])->all()];
    }

    public function history(Request $r): array
    {
        $events = BossEvent::whereIn('id', BossSortie::where('user_id', $r->user()->id)->select('event_id'))
            ->when($r->integer('before'), fn ($q, $id) => $q->where('id', '<', $id))->orderByDesc('id')->limit(30)->get();

        return $events->map(fn ($e) => ['id' => $e->id, 'name' => $e->rules['name'], 'code' => $e->rules['code'], 'start' => $e->starts_at,
            'end' => $e->ended_at, 'hp' => $e->hp, 'max' => $e->rules['hp']])->all();
    }

    public function base(Request $r): array
    {
        return ['fairies' => $this->dispatch->candidates($r->user(), null), 'items' => $this->dispatch->inventory($r->user()->id)];
    }

    public function show(Request $r, BossEvent $event): array
    {
        $this->access($r, $event);
        $u = $r->user();
        $mine = $this->mine($r, $event->id)->orderByDesc('id')->get();
        // 移動経路は未帰着分だけを遠征APIから返し、定期更新や過去の討伐履歴には載せない。
        $mine->each(function (BossSortie $sortie) {
            // 途中撤退用の区間情報も本人の遠征手帳だけで扱う。
            $sortie->stats = array_diff_key($sortie->stats, ['route' => true, 'retrace' => true, 'return_started_at' => true]);
        });
        $paid = DB::table('boss_payouts')->where(['event_id' => $event->id, 'user_id' => $u->id])->value('rewards');
        $damage = $mine->sum('damage');
        // 終了済みの履歴や状況更新では経路を再探索しない。
        $live = ! $event->ended_at && $event->starts_at <= now()->timestamp;

        // 開催のマスタ値は書き換えず、本人の詳細と戦闘中の更新には精算時と同じ率を表示する。
        $detail = $event->toArray();
        $bonus = Dispatch::terrainBonus($u, $event, $mine->last());
        $detail['rules']['terrain_bonus_percent'] = $bonus;
        if ($bonus > 0) {
            // 精算と同じ開催時点の等級を使い、任意の品目順でも表示と抽選を合わせる。
            $weights = RewardRates::forParticipant($event->rules, $bonus);
            $detail['rules']['rates'] = array_map(TerrainDropBonus::percentages(...), $weights);
        }

        return ['event' => $detail, 'now' => now()->timestamp, 'damage' => $damage, 'draws' => Battle::draws($damage, $event->rules['hp']),
            'party' => $mine->makeHidden(['reference', 'user_id', 'auto_return']),
            'count' => BossSortie::where('event_id', $event->id)->distinct()->count('character_id'),
            'rewards' => $paid ? json_decode($paid, true) : null] + ($r->boolean('status') ? [] : [
                'fairies' => $live ? $this->dispatch->candidates($u, $event) : [],
                'items' => $live ? $this->dispatch->inventory($u->id) : []]);
    }

    public function ranking(Request $r, BossEvent $event): array
    {
        $this->access($r, $event);
        $village = $r->boolean('village');
        $column = $village ? 'home_id' : 'user_id';
        $mine = $village ? $this->mine($r, $event->id)->distinct()->pluck('home_id')->all() : [$r->user()->id];
        $rows = DB::table('boss_sorties as s')->leftJoin(($village ? 'villages' : 'users').' as t', 't.id', '=', 's.'.$column)
            // 廃村後の記録は個人順位にだけ残し、複数の旧村を1つの村として合算しない。
            ->when($village, fn ($q) => $q->whereNotNull('s.home_id'))
            ->where('s.event_id', $event->id)->where('s.damage', '>', 0)->groupBy("s.$column", 't.name')
            ->selectRaw("s.$column as ref, t.name, SUM(s.damage) AS total, COUNT(DISTINCT s.character_id) AS fairies")
            ->orderByDesc('total')->orderBy('ref')->offset(max(0, $r->integer('offset')))->limit(50)->get();

        return $rows->map(fn ($row) => ['name' => $row->name ?: '名前のない村', 'damage' => (int) $row->total, 'count' => $row->fairies, 'mine' => in_array($row->ref, $mine, true)])->all();
    }

    public function send(Request $r, BossEvent $event): array
    {
        $this->access($r, $event);
        $input = $r->validate(['character' => 'required|integer', 'reference' => 'required|uuid', 'limit' => 'sometimes|integer|min:1|max:9',
            'supplies' => 'sometimes|array|list|max:4', 'supplies.*' => 'string|max:64|distinct']);

        return ['id' => $this->dispatch->send($r->user(), $event, $input)];
    }

    public function heal(Request $r, int $fairy): array
    {
        $this->dispatch->healAtBase($r->user(), $fairy, $r->validate(['code' => 'required|string|max:64', 'revision' => 'required|integer']));

        return $this->base($r);
    }

    public function change(Request $r, int $event, int $sortie): array
    {
        $data = $r->validate(['next' => 'required|integer', 'revision' => 'required|integer', 'action' => 'required|in:heal,limit,return',
            'limit' => 'required_if:action,limit|integer|between:1,9', 'code' => 'required_if:action,heal|string|max:64']);
        $this->dispatch->change($r->user(), $event, $sortie, $data);

        return ['ok' => true];
    }

    public function chat(Request $r, BossEvent $event): array
    {
        abort_unless($this->mine($r, $event->id)->exists(), 403);
        // 復旧中は終了時刻が確定するまで待つ。閉室判定は毎回実施する。
        abort_if(! $event->ended_at && $event->next_at <= now()->timestamp, 409);
        abort_if($event->ended_at && now()->timestamp >= $event->ended_at + 21600, 410, '閉室しました。');
        if ($r->isMethod('post')) {
            $body = $r->validate(['body' => 'required|string|max:100'])['body'];
            DB::transaction(function () use ($r, $event, $body) {
                $e = BossEvent::sharedLock()->findOrFail($event->id);
                $u = User::lockForUpdate()->findOrFail($r->user()->id);
                ChatBan::ensureCanSend($u);
                $at = now()->timestamp;
                abort_if(! $e->ended_at && $e->next_at <= $at, 409);
                abort_if($e->ended_at && $at >= $e->ended_at + 21600, 410);
                DB::table('boss_messages')->insert(['event_id' => $e->id, 'user_id' => $u->id, 'body' => $body, 'sent_at' => $at]);
            });
        }
        // 終了案内など発言者のないシステム行を残し、過去ログ・差分の双方で取得上限より先に除外する。
        $q = DB::table('boss_messages as m')->leftJoin('users as u', 'm.user_id', '=', 'u.id')->where('event_id', $event->id)
            ->whereNotExists(ChatMutes::matchingAuthor($r->user()->id, 'm.user_id'));
        if ($r->integer('before')) {
            $q->where('m.id', '<', $r->integer('before'));
        }
        // 離席中に60件を超えても、未取得の発言を飛び越えてカーソルを進めない。
        $after = $r->integer('after');
        if ($after) {
            $q->where('m.id', '>', $after);
        }
        $lines = $q->orderBy('m.id', $after ? 'asc' : 'desc')->limit(60)->get(['m.id', 'm.user_id', 'm.body', 'm.sent_at', 'u.name']);

        return ['until' => $event->ended_at ? $event->ended_at + 21600 : null, 'next' => $event->next_at, 'lines' => $after ? $lines : $lines->reverse()->values()];
    }
}

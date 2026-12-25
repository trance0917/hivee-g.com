<?php

namespace App\Services\Bosses;

use App\Models\BossEvent;
use App\Models\BossSortie;
use App\Models\Character;
use App\Models\User;
use App\Models\Village;
use App\Services\ExpeditionBooking;
use App\Services\ExpeditionRules;
use App\Services\TravelBonuses;
use App\Services\VillageTerritory;
use App\Services\WarehouseStock;
use App\Services\WeaponEffects;
use App\Services\FairyRange;
use Illuminate\Support\Facades\DB;

final class Dispatch
{
    public function __construct(private ExpeditionBooking $booking) {}

    public static function available(Character $f): bool
    {
        return $f->name && $f->specialty && $f->village_id && ! $f->destination_village_id && ! $f->harvest_expedition_id && ! $f->boss_sortie_id;
    }

    public function candidates(User $u, ?BossEvent $event, ?int $only = null): array
    {
        // 確定時は選択した1体だけを再計算し、別の駐屯地まで経路を探索しない。
        $fairies = $u->characters()->when($only !== null, fn ($q) => $q->whereKey($only))
            // 戦闘予測にも装備セットの効果を含める。
            ->with(['equippedItems.equipmentDefinition.effects', 'equippedItems.equipmentDefinition.weaponType.effects', 'equippedItems.equipmentDefinition.equipmentSet.effects'])->get()->filter(self::available(...));
        // 攻撃・報酬の初回派遣補正とは別に、移動は派遣ごとに所属村と往復の各マスで決める。
        $paths = $event && $fairies->count() ? $this->booking->journeys(Village::findOrFail($event->village_id),
            $fairies->pluck('village_id')->unique()->values()->all(), TravelBonuses::forOwner($u->id, $u->village_id),
            withRetrace: $only !== null) : [];

        // 表示HPと次の回復予定を同じ時刻で計算し、詳細画面での再取得を必要な時だけ行う。
        $now = now()->timestamp;

        // 討伐も収穫と同じく所属村の精霊樹で範囲が広がる。
        $treeLevel = $u->village?->level ?? 0;
        return $fairies->map(function ($f) use ($u, $paths, $only, $now, $treeLevel) {
            $effects = WeaponEffects::active($f, $f->equippedItems);
            $max = FairyHealth::max($f, $effects);
            $leg = $paths[$f->village_id] ?? null;
            $hp = intdiv(FairyHealth::units($f, $u->village_id, $now, $max), 100);
            $nextRecovery = $hp < $max && $f->hp_since !== null
                ? $f->hp_since + (intdiv(max(0, $now - $f->hp_since), 60) + 1) * 60
                : null;
            $base = ['id' => $f->id, 'name' => $f->name, 'level' => $f->level, 'type' => $f->specialty->value, 'max' => $max,
                'hp' => $hp, 'next_recovery_at' => $nextRecovery, 'revision' => $f->hp_revision,
                'weapon' => (int) $effects->where('stat_code', 'boss_attack_pct')->sum('value'),
                'armor' => (int) $effects->where('stat_code', 'boss_hp_pct')->sum('value')];
            // HP回復の表示には範囲外の妖精も残すが、派遣の見積もりは付けない。
            $base += ['distance' => $leg['out']['distance'] ?? null, 'range' => FairyRange::limit($f->level, $effects, true, $treeLevel)];
            if (! $leg || $base['distance'] > $base['range']) {
                return $base;
            }
            $speed = ExpeditionRules::speed($effects);
            foreach (['out', 'back'] as $side) {
                $leg[$side] = ExpeditionRules::timeLeg($leg[$side], $f->level, $speed);
            }

            // 候補一覧に全員分の経路は載せない。派遣確定時だけ移動時間と同じ探索結果を保存する。
            if ($only !== null) {
                $base['route'] = ['out' => $leg['out']['path'], 'back' => $leg['back']['path']];
                $base['home'] = $u->village_id;
                // 途中撤退に備え、派遣時だけ往路の各区間を逆に歩く所要時間も固定する。
                if (isset($leg['out']['retrace'])) {
                    $base['retrace'] = ExpeditionRules::timeLeg(['segments' => $leg['out']['retrace']], $f->level, $speed);
                }
                foreach (['out', 'back'] as $side) {
                    if (isset($leg[$side]['offsets'])) {
                        $base['route'][$side.'_offsets'] = $leg[$side]['offsets'];
                    }
                }
            }

            return $base + ['speed' => $speed, 'seconds' => $leg['out']['seconds'],
                'back' => $leg['back']['seconds'], 'origin' => $f->village_id];
        })->values()->all();
    }

    public function inventory(int $user): array
    {
        $catalog = Catalog::supplies();

        return DB::table('user_items as u')->join('items as i', 'i.id', '=', 'u.item_id')->where('u.user_id', $user)
            ->whereIn('i.code', array_keys($catalog))->whereColumn('u.quantity', '>', 'u.reserved_quantity')->orderBy('i.id')
            ->get(['i.code', 'i.id', 'u.quantity', 'u.reserved_quantity'])->map(fn ($s) => $catalog[$s->code] + ['code' => $s->code, 'id' => $s->id, 'count' => $s->quantity - $s->reserved_quantity])->all();
    }

    public static function open(BossEvent $e, int $at): void
    {
        abort_unless(! $e->ended_at && $e->starts_at <= $at && $e->next_at > $at, 409, '戦闘の締切を過ぎました。最新の状況を確認してください。');
    }

    /** 同じ開催での再派遣・複数の妖精・移籍でも、本人の初回派遣時の抽選率と攻撃補正を使い続ける。 */
    public static function terrainBonus(User $user, BossEvent $event, ?BossSortie $first): int
    {
        if ($first !== null) {
            // 旧開催は当時の素の提供割合で精算し、過去の履歴表示も変えない。
            return $first->stats['terrain_bonus_percent'] ?? 0;
        }
        $terrain = Village::whereKey($event->village_id)->value('terrain_code');

        return $terrain ? VillageTerritory::bonusPercent($user->village_id, $terrain) : 0;
    }

    public function send(User $actor, BossEvent $event, array $input): int
    {
        // 重い経路探索は開催ロック外で済ませ、ロック後に出発地・装備・レベルを照合。
        $ref = $input['reference'];
        if ($old = BossSortie::where('reference', $ref)->first()) {
            abort_unless($old->user_id === $actor->id && $old->event_id === $event->id && $old->character_id === (int) $input['character'], 409);

            return $old->id;
        }
        $quote = $this->candidates($actor, $event, (int) $input['character'])[0] ?? null;
        abort_unless(isset($quote['seconds']), 409, 'この妖精は派遣できません。');

        return DB::transaction(function () use ($actor, $event, $input, $quote, $ref) {
            $e = BossEvent::lockForUpdate()->findOrFail($event->id);
            $u = User::lockForUpdate()->findOrFail($actor->id);
            $f = $u->characters()->lockForUpdate()->findOrFail($input['character']);
            $at = now()->timestamp;
            self::open($e, $at);
            abort_unless($quote['home'] === $u->village_id && $event->village_id === $e->village_id, 409, '村が変わりました。派遣先を確認してください。');
            abort_unless(self::available($f) && $quote['origin'] === $f->village_id && $quote['level'] === $f->level && $u->village_id, 409, '妖精の状態が変わりました。');
            $effects = WeaponEffects::active($f);
            abort_if($quote['distance'] > FairyRange::limit($f->level, $effects, true, $u->village?->level ?? 0), 409, '討伐できる範囲を超えています。');
            $max = FairyHealth::max($f, $effects);
            $hp = intdiv(FairyHealth::units($f, $u->village_id, $at, $max), 100);
            abort_if($hp * 2 < $max, 409, '派遣にはHPが50%以上必要です。');
            $arrival = $at + $quote['seconds'];
            $last = $e->starts_at + intdiv($e->ends_at - $e->starts_at, $e->period) * $e->period;
            abort_if($arrival > $last, 409, '最終戦に間に合いません。');
            $items = collect($this->inventory($u->id))->keyBy('code');
            $buffs = $ids = [];
            foreach ($input['supplies'] ?? [] as $code) {
                $item = $items->get($code);
                abort_unless($item && $item['kind'] !== 'heal' && ! isset($buffs[$item['kind']]), 409, '持ち込み品を選び直してください。');
                $buffs[$item['kind']] = $item['value'];
                $ids[] = $item['id'];
            }
            $cap = 1 + intdiv($f->level, 12) + ($buffs['wing'] ?? 0);
            $limit = (int) ($input['limit'] ?? $cap);
            abort_unless($limit >= 1 && $limit <= $cap, 422, '攻撃回数を確認してください。');
            $weapon = (int) $effects->where('stat_code', 'boss_attack_pct')->sum('value');
            abort_if($quote['weapon'] !== $weapon || $quote['max'] !== $max || $quote['speed'] !== ExpeditionRules::speed($effects), 409, '装備が変わりました。');
            // 開催と本人をロックした後に決める。最初の派遣が無傷で帰還しても補正を変えない。
            $first = BossSortie::where('event_id', $e->id)->where('user_id', $u->id)->orderBy('id')->first(['stats']);
            $terrain = self::terrainBonus($u, $e, $first);
            $rate = $e->rules[$f->specialty->value === 1 ? 'hunt' : 'gather'];
            // 武器・果実・相性に地形を乗算し、1撃の確定時だけ切り捨てる。連戦時は保存済みの hit を使う。
            $hit = max(1, intdiv(
                (18 + 2 * $f->level) * (100 + $weapon) * (100 + ($buffs['fruit'] ?? 0)) * $rate * (100 + $terrain),
                100_000_000
            ));
            $taken = intdiv($e->rules['counter'] * (100 - ($buffs['guard'] ?? 0)), 100);
            // 倉庫ロック下で一度だけ引き落とす。未攻撃の派遣のみ帰着時に戻す。
            foreach ($ids as $item) {
                WarehouseStock::change($u->id, $item, -1);
            }
            $stats = compact('cap', 'hit', 'taken', 'buffs') + ['level' => $f->level, 'name' => $f->name, 'items' => $ids, 'origin' => $f->village_id,
                'back' => $quote['back'], 'route' => $quote['route'], 'max' => FairyHealth::max($f, $effects, $buffs['dew'] ?? 0)];
            $stats['terrain_bonus_percent'] = $terrain;
            if (isset($quote['retrace'])) {
                $stats['retrace'] = $quote['retrace'];
            }
            $s = BossSortie::create(['event_id' => $e->id, 'user_id' => $u->id, 'character_id' => $f->id, 'home_id' => $u->village_id, 'reference' => $ref,
                'stats' => $stats, 'sent_at' => $at, 'arrives_at' => $arrival, 'hp' => $hp, 'hit_limit' => $limit]);
            $f->boss_sortie_id = $s->id;
            $f->stationed_at = null;
            $f->hp_since = null;
            $f->hp_units = $hp * 100;
            $f->hp_revision++;
            $f->save();

            return $s->id;
        }, 3);
    }

    public function change(User $actor, int $event, int $sortie, array $data): void
    {
        DB::transaction(function () use ($actor, $event, $sortie, $data) {
            $e = BossEvent::lockForUpdate()->findOrFail($event);
            $s = BossSortie::where('event_id', $event)->where('user_id', $actor->id)->lockForUpdate()->findOrFail($sortie);
            $u = User::lockForUpdate()->findOrFail($actor->id);
            $at = now()->timestamp;
            self::open($e, $at);
            abort_if($s->returns_at || ! $s->hp || $e->next_at !== (int) $data['next'] || $s->revision !== (int) $data['revision'], 409, '状況が変わりました。再確認してください。');
            if ($data['action'] === 'return') {
                $s->retreat($at, 'manual');
            } else {
                abort_if($s->arrives_at > $at, 409, '到着後に操作できます。');
                if ($data['action'] === 'limit') {
                    abort_if($data['limit'] > $s->stats['cap'], 422, '攻撃上限を超えています。');
                    $s->hit_limit = $data['limit'];
                } else {
                    abort_if($s->hp >= $s->stats['max'], 409, 'HPは満タンです。');
                    $s->hp = min($s->stats['max'], $s->hp + $this->useHeal($u, $data['code']));
                }
            }
            $s->revision++;
            $s->save();
        }, 3);
    }

    public function healAtBase(User $actor, int $id, array $data): void
    {
        DB::transaction(function () use ($actor, $id, $data) {
            $u = User::lockForUpdate()->findOrFail($actor->id);
            $f = $u->characters()->lockForUpdate()->findOrFail($id);
            abort_unless(self::available($f) && (int) $data['revision'] === $f->hp_revision, 409, '妖精の状態が変わりました。');
            $at = now()->timestamp;
            $max = FairyHealth::max($f);
            $units = FairyHealth::units($f, $u->village_id, $at, $max);
            abort_if($units >= $max * 100, 409, 'HPは満タンです。');
            $f->hp_units = min($max * 100, $units + $this->useHeal($u, $data['code']) * 100);
            $f->hp_since = $at - (($at - ($f->hp_since ?? $at)) % 60);
            $f->hp_revision++;
            $f->save();
        }, 3);
    }

    private function useHeal(User $u, string $code): int
    {
        $item = collect($this->inventory($u->id))->firstWhere('code', $code);
        abort_unless($item && $item['kind'] === 'heal', 409, '回復品がありません。');
        WarehouseStock::change($u->id, $item['id'], -1);

        return $item['value'];
    }
}

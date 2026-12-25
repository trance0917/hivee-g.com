<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class TerrainBlessings
{
    /** 地形ボーナスとは異なり、中心にも1票。旧村は登録されている土地だけを母数に使う。 */
    private static function lands(int $village): array
    {
        return DB::table('villages')->where('center_village_id', $village)->orderBy('id')
            ->pluck('terrain_code')->map(fn ($code) => 'blessing_'.$code)->all();
    }

    /** 6段階を1回で読み、運営が保存中でもコインと明細が異なる版にならないようにする。 */
    public static function rewards(): \Illuminate\Support\Collection
    {
        return DB::table('blessing_rewards as r')
            ->leftJoin('blessing_reward_items as d', 'd.threshold', '=', 'r.threshold')
            ->leftJoin('items as i', 'i.id', '=', 'd.item_id')
            ->orderBy('r.threshold')->orderBy('d.position')
            ->get(['r.threshold', 'r.coins', 'd.item_id', 'd.quantity', 'i.name'])
            ->groupBy('threshold')->map(fn ($lines) => [
                'threshold' => $lines->first()->threshold, 'coins' => $lines->first()->coins,
                'items' => $lines->whereNotNull('item_id')->map(fn ($line) => [
                    'item_id' => $line->item_id, 'name' => $line->name, 'quantity' => $line->quantity,
                ])->values()->all(),
            ])->values();
    }

    /** 過去の村で得た祝福も、消費や移籍によらず確認できる。 */
    public static function progress(int $owner, int $village): array
    {
        $lands = array_count_values(self::lands($village));
        $progress = DB::table('user_blessings')->where('user_id', $owner)->get()->keyBy('item_id');
        $rows = DB::table('items')->whereIn('code', array_keys($lands))->orWhereIn('id', $progress->keys())
            ->orderBy('name')->get(['id', 'code', 'name'])->map(function ($item) use ($lands, $progress) {
                $saved = $progress->get($item->id);
                return ['name' => $item->name, 'code' => $item->code, 'cells' => $lands[$item->code] ?? 0,
                    'total' => (int) ($saved->total ?? 0), 'awarded' => array_keys(json_decode($saved->awarded ?? '[]', true))];
            });
        return ['lands' => $rows, 'rewards' => self::rewards()];
    }

    /** 1回の奉納は最大50種×9999個。乱数をまとめて作り、余りの出目を捨てて偏りをなくす。 */
    private static function roll(int $count, int $sides): array
    {
        $hits = array_fill(0, $sides, 0);
        $limit = intdiv(256, $sides) * $sides;
        while ($count > 0) {
            foreach (count_chars(random_bytes(min(65536, $count)), 1) as $byte => $n) {
                if ($byte < $limit) {
                    $hits[$byte % $sides] += $n;
                    $count -= $n;
                }
            }
        }
        return $hits;
    }

    /** 呼出元で本人と精霊樹をロックし、奉納履歴の重複を確認してから1度だけ呼ぶ。 */
    public static function grant(int $owner, int $village, array $items, string $reference): array
    {
        $lands = self::lands($village);
        abort_unless($lands, 409, '所属村の土地を確認できません。');
        $counts = array_fill_keys(['normal', 'rare', 'super_rare', 'epic'], 0);
        foreach ($items as $item) {
            $counts[$item['rarity']] += $item['quantity'];
        }
        $number = self::roll($counts['normal'], 10)[0]
            + $counts['rare'] - self::roll($counts['rare'], 5)[0]
            + 2 * $counts['super_rare'] + 10 * $counts['epic'];

        // 確定分も1個ずつ独立抽選。倉庫と累計への書き込みは種類ごとにまとめる。
        $draws = [];
        foreach (self::roll($number, count($lands)) as $index => $quantity) {
            if ($quantity) {
                $code = $lands[$index];
                $draws[$code] = ($draws[$code] ?? 0) + $quantity;
            }
        }
        $saved = DB::table('user_blessings')->where('user_id', $owner)->lockForUpdate()->get()->keyBy('item_id');
        $materials = DB::table('items')->whereIn('code', array_keys($draws))->orWhereIn('id', $saved->keys())
            ->orderBy('id')->get(['id', 'code', 'name']);
        abort_if(array_diff_key($draws, $materials->keyBy('code')->all()), 409, '祝福の品目が未登録です。');
        $rewards = self::rewards()->filter(fn ($r) => $r['coins'] > 0 || $r['items']);
        $received = $gifts = $stock = [];
        $coins = 0;
        foreach ($materials as $item) {
            $row = $saved->get($item->id);
            $awarded = json_decode($row->awarded ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $quantity = $draws[$item->code] ?? 0;
            $total = ($row->total ?? 0) + $quantity;
            $changed = $quantity > 0;
            if ($quantity) {
                $stock[$item->id] = ($stock[$item->id] ?? 0) + $quantity;
                $received[] = ['code' => $item->code, 'name' => $item->name, 'quantity' => $quantity, 'total' => $total];
            }
            // 未設定の段階は消化しない。設定後最初の奉納で、過去に達成した別地形の分も渡す。
            foreach ($rewards as $reward) {
                $threshold = $reward['threshold'];
                if ($total < $threshold || isset($awarded[$threshold])) {
                    continue;
                }
                $changed = true;
                $awarded[$threshold] = ['reference' => $reference] + $reward;
                foreach ($reward['items'] as $line) {
                    $id = $line['item_id'];
                    $stock[$id] = ($stock[$id] ?? 0) + $line['quantity'];
                }
                $coins += $reward['coins'];
                $gifts[] = ['blessing' => $item->name, 'code' => $item->code] + $reward;
            }
            if ($changed) {
                DB::table('user_blessings')->updateOrInsert(['user_id' => $owner, 'item_id' => $item->id],
                    ['total' => $total, 'awarded' => json_encode($awarded, JSON_THROW_ON_ERROR)]);
            }
        }
        ksort($stock);
        foreach ($stock as $id => $quantity) {
            WarehouseStock::change($owner, $id, $quantity);
        }
        // 奉納と同じ本人ロック・取引内でまとめて記帳。複数地形を同時達成しても台帳は奉納1件につき1行。
        if ($coins > 0) {
            ShopWallet::gift($owner, 'blessing:'.$reference, '精霊樹の祝福・累計報酬', $coins);
        }
        return compact('received', 'gifts');
    }
}

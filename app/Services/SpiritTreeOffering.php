<?php

namespace App\Services;

use App\Models\User;
use App\Models\Village;
use App\Services\Bosses\Catalog;
use Illuminate\Support\Facades\DB;

final class SpiritTreeOffering
{
    public function __construct(private readonly ExperienceService $experience) {}

    public function choices(User $owner, Village $village): array
    {
        abort_unless($owner->village_id === $village->id, 403, '奉納できるのは所属村だけです。');
        abort_unless($village->hasSpiritTree(), 409, 'この村には精霊樹がありません。');
        $preferences = SpiritTreePreference::current();
        $goals = SpiritTreeGrowth::goals($village);
        $needed = $this->bossRemaining($village, $goals);

        return [
            'previous_transfer' => $owner->village_transfer_token,
            'enabled' => (bool) config('village.offering.enabled'),
            'remaining_exp' => $this->remainingExp($village),
            'exp' => $village->exp,
            'next_milestone' => SpiritTreeGrowth::nextLevel($village),
            'goals' => $goals,
            'preferences' => $preferences,
            // 奉納の受付が停止中でも、手持ちの品と単価は確認できる。
            'items' => array_values($this->materials($owner->id, $preferences, $needed)),
            'blessings' => TerrainBlessings::progress($owner->id, $village->id),
        ];
    }

    public function contribute(User $owner, Village $village, array $validated): array
    {
        $reference = strtolower($validated['reference']);
        $selection = $this->selection($validated['items']);

        return DB::transaction(function () use ($owner, $village, $validated, $reference, $selection) {
            // 倉庫の他の操作や移籍と同じく、所有者の行を最初にロックする。
            $user = User::lockForUpdate()->findOrFail($owner->id);
            $receipt = DB::table('spirit_tree_events')
                ->where(['user_id' => $user->id, 'reference' => $reference])->first();
            if ($receipt) {
                // 在庫や単価、所属が変わっていても同一の再送には当時の結果だけを返す。
                abort_unless($receipt->kind === 'offering' && (int) $receipt->village_id === $village->id
                    && $this->selection(json_decode($receipt->items, true, 512, JSON_THROW_ON_ERROR)) === $selection,
                    409, '別の奉納に使われた受付番号です。');

                return $this->result($user->id, (array) $receipt);
            }

            abort_unless($user->village_id === $village->id, 403, '奉納できるのは所属村だけです。');
            // 同じ村に戻った場合も、移籍前に開いたままの確認画面からは受け付けない。
            abort_if($user->village_transfer_token !== $validated['previous_transfer'], 409, '所属村が変わりました。奉納画面を開き直してください。');
            $target = Village::with(['terrain' => fn ($q) => $q->sharedLock()])->lockForUpdate()->findOrFail($village->id);
            abort_unless($target->hasSpiritTree() && config('village.offering.enabled'), 409, 'この精霊樹には現在奉納できません。');
            // 確認画面を開いた間に他の村人が昇格させたら、異なる節目への奉納をいったん止める。
            abort_if((int) $validated['next_milestone'] !== SpiritTreeGrowth::nextLevel($target), 409,
                '精霊樹が成長し、次の奉納条件に切り替わりました。もう一度確認してください。');

            // 確認中に好みが切り替わる可能性があるため、画面の表示を信用せず村のロック後に再計算する。
            $preferences = SpiritTreePreference::current();
            $needed = $this->bossRemaining($target, SpiritTreeGrowth::goals($target, true));
            $stock = $this->materials($user->id, $preferences, $needed, array_column($selection, 'item_id'));
            $items = [];
            $total = 0;
            foreach ($selection as $line) {
                $item = $stock[$line['item_id']] ?? null;
                abort_if(! $item || $item['available'] < $line['quantity'], 409, '奉納できる収穫物が不足しています。');
                abort_if($item['unit_exp'] !== $line['unit_exp'], 409, '奉納EXPが変更されました。もう一度確認してください。');
                if ($item['source'] === 'boss') {
                    // 同グレードの複数のボス素材を一括で指定したときも残数を超えない。
                    $needed[$item['rarity']] -= $line['quantity'];
                    abort_if($needed[$item['rarity']] < 0, 409, 'ボス素材の必要数を超えています。もう一度確認してください。');
                }
                // 申告された単価は確認にだけ使う。履歴には確定時点の品名・等級・単価を残す。
                $total += $item['unit_exp'] * $line['quantity'];
                unset($item['available']);
                $items[] = $item + ['quantity' => $line['quantity']];
                WarehouseStock::change($user->id, $item['item_id'], -$line['quantity']);
            }

            // 上限に届く分だけ村に加算し、到達後も奉納者の功績には全額を残す。
            $before = $target->level;
            $beforeExp = $target->exp;
            // 全品目をまとめて1度だけ加算し、複数レベル上昇時の村人への通知も1件にまとめる。
            $this->experience->offer($target, $items, $total);
            $target->refresh();
            $treeExp = $target->exp - $beforeExp;
            // 受領番号の重複確認後、消費・EXP・祝福・累計報酬を同じ取引で確定する。
            $blessings = TerrainBlessings::grant($user->id, $target->id, $items, $reference);
            $event = [
                'blessings' => json_encode($blessings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'kind' => 'offering', 'importance' => 1, 'village_id' => $target->id, 'user_id' => $user->id,
                'reference' => $reference, 'before_level' => $before, 'after_level' => $target->level,
                'total_exp' => $total, 'tree_exp' => $treeExp, 'quantity' => array_sum(array_column($items, 'quantity')),
                'items' => json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'created_at' => now(),
            ];
            DB::table('spirit_tree_events')->insert($event);

            return $this->result($user->id, $event);
        }, 5);
    }

    /** 村の成長上限を表示と確定で共用し、過去に上限を超えた村のEXPも減らさない。 */
    private function remainingExp(Village $village): int
    {
        $thresholds = $village->experienceThresholds();
        $limit = array_key_last($thresholds);

        return $village->level >= $limit ? 0 : max(0, $thresholds[$limit] - $village->exp);
    }

    /** 品目IDの昇順で在庫を扱い、同じ明細の並べ替えは同一の取引とみなす。 */
    private function selection(array $items): array
    {
        return collect($items)->map(fn ($line) => [
            'item_id' => (int) $line['item_id'], 'quantity' => (int) $line['quantity'], 'unit_exp' => (int) $line['unit_exp'],
        ])->sortBy('item_id')->values()->all();
    }

    private function bossRemaining(Village $village, array $goals): array
    {
        $needed = [];
        if (($goals[0]['level'] ?? null) === SpiritTreeGrowth::nextLevel($village)) {
            foreach ($goals[0]['rows'] as $row) {
                if ($row['source'] === 'boss' && $row['required'] > $row['offered']) {
                    $needed[$row['rarity']] = $row['required'] - $row['offered'];
                }
            }
        }

        return $needed;
    }

    /** 遠征の確保分を除いた本人の収穫物と対象素材を提示し、確定時は選択分だけを再取得する。 */
    private function materials(int $owner, array $preferences, array $needed, ?array $ids = null): array
    {
        // 「その他」全体やボス戦の消耗品を含めず、ボスの報酬素材コードだけを許可する。
        $bossCodes = array_keys(array_filter(Catalog::goods(), fn ($entry) => $entry[1] === 'other'));
        $query = DB::table('user_items as s')->join('items as i', 'i.id', '=', 's.item_id')
            ->join('item_categories as c', 'c.id', '=', 'i.category_id')
            ->where('s.user_id', $owner)->whereColumn('s.quantity', '>', 's.reserved_quantity')
            ->where(function ($query) use ($needed, $bossCodes) {
                // 祝福は収穫物と同じ素材扱いだが、再奉納して抽選し直すことはできない。
                $query->where(fn ($harvest) => $harvest->where('c.code', 'harvest')->where('i.code', 'not like', 'blessing%'));
                if ($needed) {
                    $query->orWhere(fn ($boss) => $boss->where('c.code', 'other')->whereIn('i.code', $bossCodes)
                        ->whereIn('i.rarity', array_keys($needed)));
                }
            })
            ->orderBy('s.item_id');
        if ($ids !== null) {
            $query->whereIn('s.item_id', $ids)->sharedLock();
        }
        $rows = $query->get(['s.item_id', 'i.code', 'i.name', 'i.rarity', 'c.code as category',
            DB::raw('s.quantity - s.reserved_quantity AS available')]);
        $rates = config('village.offering.exp');
        // 好みの倍率は全村共通。選出されていない品は通常の100%で計算する。
        $percentages = array_column($preferences, 'percent', 'item_id');
        $items = [];
        foreach ($rows as $row) {
            $unit = $rates[$row->rarity] ?? 0;
            if (is_int($unit) && $unit > 0) {
                // 同じ個数なら分けて納めても同額になるよう、1個ごとに整数で評価する。
                $row->item_id = (int) $row->item_id;
                $row->source = $row->category === 'harvest' ? 'harvest' : 'boss';
                $row->preferred = isset($percentages[$row->item_id]);
                $row->percent = (int) ($percentages[$row->item_id] ?? 100);
                $row->unit_exp = $row->source === 'boss' ? 0 : intdiv($unit * $row->percent, 100);
                // BIGINTは文字列で返し、ブラウザで在庫数を丸めない。
                $row->available = (string) $row->available;
                $items[$row->item_id] = (array) $row;
            }
        }

        return $items;
    }

    /** 再送時も倉庫のゲージだけは最新値を返す。 */
    private function result(int $owner, array $event): array
    {
        $blessings = isset($event['blessings']) ? json_decode($event['blessings'], true, flags: JSON_THROW_ON_ERROR)
            : ['received' => [], 'gifts' => []];
        // 旧版の奉納を再送しても、現在の報酬設定を参照せず受取当時の品目だけを表示する。
        foreach ($blessings['gifts'] as $index => $gift) {
            if (!isset($gift['items'])) {
                $blessings['gifts'][$index] = [
                    'blessing' => $gift['blessing'], 'threshold' => $gift['threshold'], 'coins' => 0,
                    'items' => [['name' => $gift['name'], 'quantity' => $gift['quantity']]],
                ];
            }
        }
        return [
            'ok' => true, 'total_exp' => (int) $event['total_exp'], 'tree_exp' => (int) $event['tree_exp'],
            'quantity' => (int) $event['quantity'],
            'blessings' => $blessings,
            'before_level' => (int) $event['before_level'], 'after_level' => (int) $event['after_level'],
            'usage' => ['used' => WarehouseStock::used($owner), 'capacity' => WarehouseStock::capacity($owner)],
        ];
    }
}

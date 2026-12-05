<?php

namespace App\Services;

use App\Models\Character;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class CharacterHarvest
{
    private const BELL_EFFECT = 'additional_harvest_draws';

    public function __construct(private readonly HarvestDropCalculator $drops) {}

    /** 鈴の残数・重量・収穫番号は表示用。確定時には所有者をロックして取り直す。 */
    public function options(User $owner, Character $fairy): array
    {
        $village = $fairy->stayVillage;
        $atHome = $owner->village_id !== null && (int) $owner->village_id === (int) $fairy->village_id;
        $bells = DB::table('consumable_effects as e')->join('items as i', 'i.id', '=', 'e.item_id')
            ->join('item_categories as cat', 'cat.id', '=', 'i.category_id')
            ->leftJoin('character_items as bag', fn ($join) => $join->on('bag.item_id', '=', 'i.id')->where('bag.character_id', $fairy->id))
            ->leftJoin('user_items as shelf', fn ($join) => $join->on('shelf.item_id', '=', 'i.id')->where('shelf.user_id', $owner->id))
            ->where('e.effect_code', self::BELL_EFFECT)->where('cat.code', 'consumable')->orderBy('e.value')
            ->get(['i.code', 'i.name', 'e.value', 'bag.quantity as carried', 'shelf.quantity as stored'])
            ->map(fn ($row) => ['code' => $row->code, 'name' => $row->name, 'bonus' => (int) $row->value,
                'quantity' => (int) $row->carried + ($atHome ? (int) $row->stored : 0)]);
        $latest = DB::table('character_harvests')->where('character_id', $fairy->id)->orderByDesc('sequence')->first();
        $weight = $this->weight($fairy);
        $capacity = $this->capacity($fairy, WeaponEffects::active($fairy));

        return [
            'village_id' => $fairy->village_id, 'village_name' => $village?->display_name,
            'weight' => $weight, 'capacity' => $capacity, 'at_home' => $atHome, 'bells' => $bells,
            'next_sequence' => 1 + (int) ($latest->sequence ?? 0),
            'last_rewards' => $latest ? json_decode($latest->rewards, true, flags: JSON_THROW_ON_ERROR) : [],
            'unavailable' => match (true) {
                $fairy->destination_village_id !== null => '移動中は収穫できません。',
                !$village?->terrain || $village->terrain->harvestSlots()->count() !== 7 => 'ここには収穫品が設定されていません。',
                $weight >= $capacity => 'カバンがいっぱいです。',
                default => null,
            },
        ];
    }

    /** 同じ収穫番号への再送は保存済み結果を返す。鈴・限定在庫・報酬を一括で確定する。 */
    public function collect(int $ownerId, int $fairyId, int $villageId, int $sequence, ?string $bellCode): array
    {
        return DB::transaction(function () use ($ownerId, $fairyId, $villageId, $sequence, $bellCode) {
            $owner = User::query()->lockForUpdate()->findOrFail($ownerId);
            $fairy = $owner->characters()->lockForUpdate()->findOrFail($fairyId);
            $history = DB::table('character_harvests')->where('character_id', $fairy->id);
            $receipt = (clone $history)->where('sequence', $sequence)->first();
            if ($receipt) {
                abort_if($receipt->bell_code !== $bellCode || (int) $receipt->village_id !== $villageId,
                    409, '別の収穫が確定しました。最新の状態を確認してください。');

                return json_decode($receipt->rewards, true, flags: JSON_THROW_ON_ERROR);
            }
            abort_if($sequence !== 1 + (int) $history->max('sequence'), 409, '収穫の状態が変わりました。');
            abort_if($fairy->destination_village_id !== null || (int) $fairy->village_id !== $villageId,
                409, '妖精の駐屯地が変わったか、移動中です。');
            $terrain = $fairy->stayVillage?->terrain;
            abort_unless($terrain && $terrain->harvestSlots()->count() === 7, 422, 'ここには収穫品が設定されていません。');
            $effects = WeaponEffects::active($fairy);
            abort_if($this->weight($fairy) >= $this->capacity($fairy, $effects), 409, 'カバンがいっぱいです。');
            $bonus = $bellCode === null ? 0 : $this->useBell($owner, $fairy, $bellCode);

            // 追加分も同じ地形・得意系統で個別抽選する。村の数量限定枠は収穫1回につき1度だけ。
            $items = [];
            for ($i = 0; $i <= $bonus; $i++) {
                $slot = $this->drops->drawSlot($fairy, $terrain);
                $reward = $slot->item;
                // 武器は当選した通常枠の個数だけを補正する。村の限定在庫には適用しない。
                $quantity = $slot->specialty === null ? 1 : WeaponEffects::count($effects,
                    strtolower($slot->specialty->name).'_'.$slot->rarity.'_quantity', 1);
                $items[$reward->id] ??= ['item' => $reward, 'quantity' => 0];
                $items[$reward->id]['quantity'] += $quantity;
            }
            $special = $this->drawVillageItem($villageId);
            if ($special) {
                $items[$special->id] ??= ['item' => $special, 'quantity' => 0];
                $items[$special->id]['quantity']++;
            }

            $rewards = [];
            foreach ($items as $id => ['item' => $item, 'quantity' => $quantity]) {
                $stock = DB::table('character_items')->where(['character_id' => $fairy->id, 'item_id' => $id]);
                if (!$stock->increment('quantity', $quantity)) {
                    DB::table('character_items')->insert(['character_id' => $fairy->id, 'item_id' => $id, 'quantity' => $quantity]);
                }
                $rewards[] = ['code' => $item->code, 'name' => $item->name, 'quantity' => $quantity,
                    'village_bonus' => $special?->id === $id];
            }
            DB::table('character_harvests')->insert(['character_id' => $fairy->id, 'sequence' => $sequence,
                'village_id' => $villageId, 'bell_code' => $bellCode,
                'rewards' => json_encode($rewards, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'created_at' => now()]);

            return $rewards;
        }, 3);
    }

    private function weight(Character $fairy): int
    {
        return (int) DB::table('character_items as bag')->join('items', 'items.id', '=', 'bag.item_id')
            ->where('bag.character_id', $fairy->id)->sum(DB::raw('bag.quantity * items.unit_weight'));
    }

    private function capacity(Character $fairy, Collection $effects): int
    {
        // 基本重量上限に装備効果を適用する。永久増量も導入時には同じ判定箇所へ加える。
        return WeaponEffects::count($effects, 'bag_capacity', 100 + 10 * $fairy->level);
    }

    private function useBell(User $owner, Character $fairy, string $code): int
    {
        $bell = DB::table('items as i')->join('consumable_effects as e', 'e.item_id', '=', 'i.id')
            ->join('item_categories as cat', 'cat.id', '=', 'i.category_id')
            ->where('cat.code', 'consumable')->where('i.code', $code)->where('e.effect_code', self::BELL_EFFECT)
            ->first(['i.id', 'e.value']);
        abort_unless($bell && $bell->value >= 1 && $bell->value <= 3, 422, 'この品は収穫の鈴に使えません。');

        // 携行品を先に使い、所属村でのみ不足する鈴をユーザー倉庫から使用できる。
        $stocks = [DB::table('character_items')->where('character_id', $fairy->id)];
        if ($owner->village_id !== null && (int) $owner->village_id === (int) $fairy->village_id) {
            $stocks[] = DB::table('user_items')->where('user_id', $owner->id);
        }
        foreach ($stocks as $stock) {
            $quantity = (int) $stock->where('item_id', $bell->id)->lockForUpdate()->value('quantity');
            if ($quantity > 0) {
                if ($quantity === 1) {
                    $stock->delete();
                } else {
                    $stock->decrement('quantity');
                }

                return (int) $bell->value;
            }
        }
        abort(409, '選んだ鈴の在庫がありません。');
    }

    /** 村の確定率ではずれを含めて1回抽選し、当たった枠内の残存在庫から重み付きで1点選ぶ。 */
    private function drawVillageItem(int $villageId): ?Item
    {
        $table = DB::table('village_special_drop_tables')->where('village_id', $villageId)->lockForUpdate()->first();
        if (!$table) {
            return null;
        }
        $roll = random_int(1, 10000);
        if ($roll > $table->normal_rate_bps + $table->rare_rate_bps) {
            return null;
        }
        $rarity = $roll <= $table->normal_rate_bps ? 'normal' : 'rare';
        $pool = DB::table('village_special_drop_items')->where(['village_id' => $villageId, 'rarity' => $rarity])
            ->where('remaining_quantity', '>', 0)->orderBy('id')->lockForUpdate()->get();
        if ($pool->isEmpty()) {
            return null;
        }
        $ticket = random_int(1, (int) $pool->sum('weight'));
        foreach ($pool as $candidate) {
            $ticket -= $candidate->weight;
            if ($ticket <= 0) {
                DB::table('village_special_drop_items')->where('id', $candidate->id)->decrement('remaining_quantity');
                return Item::findOrFail($candidate->item_id);
            }
        }
        throw new \LogicException('村の限定品の抽選範囲が一致しません。');
    }
}

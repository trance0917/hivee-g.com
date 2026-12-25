<?php

namespace App\Services;

use App\Models\Character;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class ShopFairies
{
    public function offer(User $user): array
    {
        $slots = Character::where('user_id', $user->id)->get(['slot', 'specialty'])->keyBy('slot');
        $prices = config('shop.fairy_prices');
        // 無料の1体を含む実際の所有数で価格表を引く。所有3体なら4体目は1,200コイン。
        $price = $prices[$slots->count() - 1] ?? null;
        // 枠番号に欠番がある場合も、既存の妖精を動かさずに空き枠を使う。
        $nextSlot = 1;
        while ($slots->has($nextSlot)) {
            $nextSlot++;
        }
        $reason = match (true) {
            // 移籍中に購入済みの未確定枠を作らない。
            $user->activeJourney() !== null => '移籍先に到着してから妖精を追加してください。',
            ! $user->village_id || $slots->isEmpty() => '入村して最初の妖精を選んでください。',
            $slots->contains(fn (Character $fairy) => $fairy->specialty === null) => '購入済みの妖精を選択してください。',
            $price === null => '妖精の枠は上限です。',
            default => null,
        };

        return ['slot' => $nextSlot, 'code' => "fairy-slot-{$nextSlot}", 'price' => $reason === null ? $price : null, 'reason' => $reason];
    }

    /** 注文処理が所有者をロックした後に、表示時と同じ枠・価格かを確認して確保する。 */
    public function reserve(User $user, array $intent, int $balance): array
    {
        $offer = $this->offer($user);
        if ($offer['reason'] || $intent['code'] !== $offer['code'] || $intent['unit_coins'] !== $offer['price'] || $intent['quantity'] !== 1) {
            throw ValidationException::withMessages(['code' => $offer['reason'] ?? '妖精の枠または価格が変わりました。ショップでご確認ください。']);
        }
        if ($balance < $offer['price']) {
            throw ValidationException::withMessages(['balance' => 'コインが足りません。']);
        }

        Character::forceCreate(['user_id' => $user->id, 'village_id' => $user->village_id, 'slot' => $offer['slot']]);

        return ['provider' => 'wallet', 'product_name' => "妖精の追加（{$offer['slot']}枠目）", 'unit_coins' => $offer['price']];
    }
}

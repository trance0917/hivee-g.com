<?php

namespace App\Services;

use App\Models\Character;
use App\Models\ShopOrder;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class ShopFairies
{
    public function offer(User $user): array
    {
        $slots = Character::where('user_id', $user->id)->orderBy('slot')->get(['slot', 'specialty']);
        $prices = config('shop.fairy_prices');
        $nextSlot = ($slots->last()?->slot ?? 0) + 1;
        // 以前から複数の妖精を持つユーザーにも、初回の有料購入には初回価格を適用する。
        $purchases = ShopOrder::where('user_id', $user->id)->where('kind', 'fairy')->where('status', 'completed')->count();
        $reason = match (true) {
            ! $user->village_id || $slots->isEmpty() => '入村して最初の妖精を選んでください。',
            $slots->contains(fn (Character $fairy) => $fairy->specialty === null) => '購入済みの妖精を選択してください。',
            $nextSlot > count($prices) + 1 || ! isset($prices[$purchases]) => '妖精の枠は上限です。',
            default => null,
        };

        return ['slot' => $nextSlot, 'code' => "fairy-slot-{$nextSlot}", 'price' => $reason === null ? $prices[$purchases] : null, 'reason' => $reason];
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

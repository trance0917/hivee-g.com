<?php

namespace App\Services;

use App\Models\ShopGacha;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class ShopGachas
{
    public const TOTAL = 10000;

    public function offers(?string $code = null, ?CarbonImmutable $at = null): Collection
    {
        $today = ($at ?? CarbonImmutable::now())->setTimezone('Asia/Tokyo')->startOfDay();
        $date = $today->toDateString();
        return ShopGacha::with(['prizes' => fn ($q) => $q->when($code !== null, fn ($q) => $q->sharedLock()), 'prizes.category'])
            ->where('is_active', true)->where('price', '>', 0)
            ->where(fn ($q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $date))
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date))
            ->when($code !== null, fn ($q) => $q->whereKey($code)->sharedLock())
            ->orderBy('position')->orderBy('id')->get()->map(function ($gacha) use ($today) {
                $prizes = [];
                foreach ($gacha->prizes as $item) {
                    $chance = (int) $item->pivot->chance_bp;
                    if ($chance < 1 || !in_array($item->category->code, ShopBundles::CATEGORIES, true) || $item->code === 'arca') {
                        return null;
                    }
                    $prizes[] = ['id' => $item->id, 'code' => $item->code, 'name' => $item->name,
                        'rarity' => $item->rarity, 'category' => $item->category->code, 'chance_bp' => $chance];
                }
                if (array_sum(array_column($prizes, 'chance_bp')) !== self::TOTAL) {
                    return null;
                }
                $terms = ['code' => (string) $gacha->id, 'name' => $gacha->name, 'price' => (int) $gacha->price,
                    'starts_on' => $gacha->starts_on, 'ends_on' => $gacha->ends_on, 'prizes' => $prizes];
                return $terms + ['quote' => hash('sha256', json_encode($terms, JSON_THROW_ON_ERROR)),
                    'days_left' => $gacha->ends_on ? 1 + (int) $today->diffInDays(CarbonImmutable::parse($gacha->ends_on, 'Asia/Tokyo')) : null];
            })->filter()->values();
    }

    /** 呼び出し元で所有者をロックし、結果・倉庫・仕訳を同時に確定する。 */
    public function draw(int $owner, array $intent, int $paidBalance, CarbonImmutable $now): array
    {
        $count = $intent['quantity'];
        if (!in_array($count, [1, 10], true) || !ctype_digit($intent['code'])) {
            throw ValidationException::withMessages(['quantity' => 'ガチャと回数を選び直してください。']);
        }
        $offer = $this->offers($intent['code'], $now)->first();
        if (!$offer || $offer['code'] !== $intent['code'] || $offer['price'] !== $intent['unit_coins'] || $offer['quote'] !== $intent['quote']) {
            throw ValidationException::withMessages(['code' => '開催期間または抽選内容が変わりました。ガチャを選び直してください。']);
        }
        $cost = $offer['price'] * ($count === 10 ? 9 : 1);
        if ($cost > $paidBalance) {
            throw ValidationException::withMessages(['balance' => '有料コインが足りません。']);
        }
        $wins = [];
        for ($i = 0; $i < $count; $i++) {
            $wins[] = $this->prizeAt($offer['prizes'], random_int(1, self::TOTAL));
        }
        foreach (array_count_values($wins) as $itemId => $quantity) {
            WarehouseStock::change($owner, $itemId, $quantity);
        }
        return [$cost, ['provider' => 'wallet', 'product_name' => $offer['name'], 'unit_coins' => $offer['price'],
            'gacha_details' => ['quote' => $offer['quote'], 'prizes' => $offer['prizes'], 'wins' => $wins]]];
    }

    public function prizeAt(array $prizes, int $ticket): int
    {
        foreach ($prizes as $prize) {
            $ticket -= $prize['chance_bp'];
            if ($ticket <= 0) {
                return $prize['id'];
            }
        }
        throw new \LogicException('ガチャの確率合計が不足しています。');
    }
}

<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class SpiritTreePreference
{
    public static function current(): array
    {
        // 日本時間0時を境に全村が同じ5日周期で切り替わる。最初の閲覧時刻には依存させない。
        $anchor = Carbon::create(2026, 12, 19, 0, 0, 0, 'Asia/Tokyo');
        $period = (int) floor($anchor->diffInDays(now('Asia/Tokyo'), false) / 5);
        $start = $anchor->addDays($period * 5);
        $key = $start->toDateString();
        $end = $start->addDays(5)->toIso8601String();
        $query = DB::table('spirit_tree_preferences')->where('starts_on', $key);
        $picks = $query->value('picks');
        if ($picks === null) {
            // 同時に開いた場合も期間の主キーで1回だけ確定し、競合時は確定した方を読み直す。
            $picks = json_encode(self::draw(), JSON_THROW_ON_ERROR);
            if (! DB::table('spirit_tree_preferences')->insertOrIgnore(['starts_on' => $key, 'picks' => $picks])) {
                $picks = $query->sharedLock()->value('picks');
            }
        }

        $choices = json_decode($picks, true, flags: JSON_THROW_ON_ERROR);
        $items = DB::table('items as i')->join('item_categories as c', 'c.id', '=', 'i.category_id')
            ->where('c.code', 'harvest')->whereIn('i.id', array_column($choices, 'item_id'))
            ->get(['i.id as item_id', 'i.code', 'i.name', 'i.rarity', 'c.code as category'])->keyBy('item_id');
        $preferences = [];
        foreach ($choices as $choice) {
            if ($item = $items->get($choice['item_id'])) {
                $preferences[] = (array) $item + [
                    'percent' => (int) config($choice['special'] ? 'village.offering.special_percent' : 'village.offering.preference_percent'),
                    'ends_at' => $end,
                ];
            }
        }

        return $preferences;
    }

    private static function draw(): array
    {
        // 全地形・両系統の同じ品は1候補。先に全グレードから3品、残りのSR・エピックから特別枠を引く。
        $pool = DB::table('items as i')->join('item_categories as c', 'c.id', '=', 'i.category_id')
            ->where('c.code', 'harvest')
            ->whereIn('i.id', DB::table('terrain_harvest_items')->select('item_id'))
            ->get(['i.id', 'i.rarity'])->shuffle();
        $regular = $pool->take(3);
        $rest = $pool->slice(3);
        $eligible = static fn ($item) => in_array($item->rarity, ['super_rare', 'epic'], true);
        $special = $rest->first($eligible);
        // 候補の少ない環境で上位品が全て通常枠に入ったら、1品を特別枠へ移して空きを補う。
        if (! $special && ($special = $regular->first($eligible))) {
            $regular = $regular->reject(fn ($item) => $item->id === $special->id);
            if ($rest->isNotEmpty()) {
                $regular->push($rest->first());
            }
        }
        $picks = $regular->map(fn ($item) => ['item_id' => (int) $item->id, 'special' => false])->values()->all();
        if ($special) {
            $picks[] = ['item_id' => (int) $special->id, 'special' => true];
        }

        return $picks;
    }
}

<?php

namespace App\Services;

use App\Enums\CharacterSpecialty;
use App\Enums\VillageDropSource;
use App\Models\HarvestExpedition;
use App\Models\Item;

final class ExpeditionHarvest
{
    public function __construct(private readonly HarvestDropCalculator $drops) {}

    /** 到着時刻・受付順は呼出元が直列化する。村独自枠は鈴やLvによらず妖精ごとに一度。 */
    public function resolve(HarvestExpedition $trip): void
    {
        $members = $trip->members;
        $supplies = $members->pluck('supplies')->collapse();
        $bells = $supplies->sum(fn ($s) => $s['effect'] === 'additional_harvest_draws' ? $s['value'] * $s['quantity'] : 0);
        $nectars = $supplies->where('effect', 'expedition_exp_percent')->pluck('value')->sortDesc()->values();
        // 6分の1パーセント単位で保持し、花蜜の1/2・1/3の端数は最終EXPで丸める。
        $nectarSixths = 600;
        foreach ($nectars as $rank => $value) {
            $nectarSixths += ($value - 100) * [6, 3, 2][$rank];
        }
        // 各自の出発時Lvで決まる採集効果を、通常の追加抽選も含めて全員に適用する。
        $gatheringBonus = ExpeditionRules::partyBonus($members, CharacterSpecialty::Gathering);
        // 合同収穫では個人と精霊樹で別々に最高値を使い、当落は妖精ごとに決める。
        $personalBps = (int) $members->max('personal_start_bps');
        $treeBps = (int) $members->max('tree_start_bps');
        // 出発時の所属村ごとに目的地の地形を照合する。合同遠征でも他の村の地形補正は共有しない。
        $terrainBonuses = [];
        // 合同収穫は受付順の先頭が発見者。同じ遠征で箱を何度も探索せず、追加分はEXP計算から外す。
        $finder = $members->sortBy('id')->first();
        $treasure = app(TreasureChests::class)->findAt($trip->target_id, $finder->user_id, 'fairy');
        foreach ($members as $m) {
            $terrainBonus = $terrainBonuses[$m->home_id] ??= VillageTerritory::bonusPercent($m->home_id, $trip->target->terrain_code);
            $fairy = $m->fairy;
            $fairy->level = $m->level;
            $fairy->specialty = CharacterSpecialty::from($m->specialty);
            $effects = collect($m->equipment);
            $awards = [];
            $draws = ExpeditionRules::draws($m->level, $bells + $members->count() - 1);
            foreach (HuntingMastery::drawOrigins($draws, $personalBps, $treeBps) as $source) {
                $slot = $this->drops->drawSlot($fairy, $trip->target->terrain, $gatheringBonus, $terrainBonus);
                $count = $slot->specialty === null ? 1 : WeaponEffects::count($effects,
                    strtolower($slot->specialty->name).'_'.$slot->rarity.'_quantity', 1);
                if ($count > 0) {
                    $awards[] = $this->awardLine($slot->item, $slot->rarity, $count, false) + ['mastery_bonus' => $source];
                }
            }
            // 妖精の遠征は現地採集と別枠。GPS用の当選率や在庫には触れない。
            if ($special = VillageSpecialDrops::draw($trip->target_id, VillageDropSource::Fairy)) {
                $awards[] = $this->awardLine($special[0], $special[1], 1, true);
            }
            $base = array_sum(array_map(fn ($a) => $a['quantity'] * ExpeditionRules::EXPERIENCE[$a['rarity']], $awards));
            if ($m === $finder) {
                array_push($awards, ...$treasure);
            }
            $m->update(['rewards' => $awards, 'exp' => ExpeditionRules::experience($base, $m->level, $members->pluck('level')->all(), $nectarSixths / 6)]);
            HuntingMastery::record($m, $trip->target_id);
        }
    }

    private function awardLine(Item $item, string $rarity, int $quantity, bool $special): array
    {
        return ['item_id' => $item->id, 'code' => $item->code, 'name' => $item->name, 'category' => $item->category->code,
            'rarity' => $rarity, 'quantity' => $quantity, 'village_bonus' => $special];
    }
}

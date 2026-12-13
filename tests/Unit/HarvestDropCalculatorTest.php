<?php

namespace Tests\Unit;

use App\Enums\CharacterSpecialty;
use App\Models\Character;
use App\Services\HarvestDropCalculator;
use Tests\TestCase;

class HarvestDropCalculatorTest extends TestCase
{
    public function test_base_rates_match_for_both_specialties_and_rarer_drops_increase_through_the_level_cap(): void
    {
        $calculator = new HarvestDropCalculator;
        foreach (CharacterSpecialty::cases() as $specialty) {
            $previous = [];
            foreach (array_keys(config('progression.character')) as $level) {
                $slots = $calculator->weights($specialty, $level);
                $weights = array_column($slots, 'weight');
                $this->assertSame(30_000_000_000, array_sum($weights));
                foreach ($slots as $slot) {
                    $key = ($slot['specialty']?->name ?? 'common').'.'.$slot['rarity'];
                    if ($level === 1) {
                        // 3万口で比較すれば、0.40ポイントを2対1に割っても端数の丸めが発生しない。
                        $expected = ['normal' => 8455, 'rare' => 1287, 'super_rare' => 198, 'epic' => 180];
                        $tickets = $expected[$slot['rarity']] * ($slot['specialty'] === $specialty ? 2 : 1);
                        $this->assertSame(array_sum($weights) * $tickets, $slot['weight'] * 30_000);
                    } elseif ($slot['rarity'] !== 'normal') {
                        $this->assertGreaterThan($previous[$key], $slot['weight']);
                    }
                    $previous[$key] = $slot['weight'];
                }
            }
        }
    }

    public function test_shared_gathering_boost_keeps_total_and_respects_level_and_rarity(): void
    {
        $calculator = new HarvestDropCalculator;
        foreach (CharacterSpecialty::cases() as $specialty) {
            foreach ([1, 20, 30, 40, 50] as $level) {
                $base = $calculator->weights($specialty, $level);
                foreach ([1, 2, 3] as $n) {
                    $boosted = $calculator->weights($specialty, $level, $n);
                    $this->assertSame(array_sum(array_column($base, 'weight')) * 100, array_sum(array_column($boosted, 'weight')));
                    foreach ($boosted as $i => $slot) {
                        $this->assertGreaterThanOrEqual(0, $slot['weight']);
                        if ($slot['rarity'] !== 'normal') {
                            $this->assertSame($base[$i]['weight'] * (100 + 5 * $n), $slot['weight']);
                        }
                    }
                }
            }
        }
    }

    public function test_party_speed_and_reward_use_independent_best_level_and_equipment(): void
    {
        $rules = \App\Services\ExpeditionRules::class;
        $this->assertSame(105, $rules::seconds(120, 11, 10));
        $this->assertSame(100, $rules::seconds(120, 11, 10, 1));
        $this->assertSame(97, $rules::seconds(120, 50, 0));
        $this->assertSame(93, $rules::partySeconds(120, collect([['level'=>30,'specialty'=>2,'speed'=>5], ['level'=>1,'specialty'=>1,'speed'=>10]])));
        $this->assertSame(324, $rules::experience(120, 1, [1,30], 200));
        $this->assertSame(300, $rules::experience(120, 30, [1,30], 200));
        $this->assertSame(145, $rules::experience(100, 15, [1,15,30], 100));
        $this->assertSame(2, $rules::draws(20, 0));
        $this->assertSame(3, $rules::draws(40, 0));
        $this->assertContains($rules::draws(50, 9), [12,13]);
    }

    public function test_only_epic_and_normal_weights_change_at_every_level(): void
    {
        $calculator = new HarvestDropCalculator;
        foreach (array_keys(config('progression.character')) as $level) {
            $slots = $calculator->weights(CharacterSpecialty::Gathering, $level);
            $total = array_sum(array_column($slots, 'weight'));
            foreach ($slots as $slot) {
                $steps = $level - 1;
                if ($slot['rarity'] === 'epic') {
                    $this->assertSame($total * (60 + $steps), $slot['weight'] * 10_000);
                } elseif (in_array($slot['rarity'], ['rare', 'super_rare'], true)) {
                    $share = $slot['specialty'] === CharacterSpecialty::Gathering ? 2 : 1;
                    $withinGroup = $slot['rarity'] === 'rare' ? 1300 + 5 * $steps : 200 + 2 * $steps;
                    // 変更前と同じレア・スーパーレアの絶対確率を全レベルで検証する。
                    $this->assertSame(100 * $share * (9900 - $steps) * $withinGroup, $slot['weight']);
                }
            }
        }
    }

    public function test_draw_uses_common_epic_slot_when_epic_rate_is_one_hundred_percent(): void
    {
        config(['harvest.drop_rates.epic' => ['base' => 10_000, 'per_level' => 0]]);
        $character = new Character(['specialty' => CharacterSpecialty::Gathering]);
        $character->level = 10;
        $this->assertSame(['specialty' => null, 'rarity' => 'epic'], (new HarvestDropCalculator)->draw($character));
    }
}

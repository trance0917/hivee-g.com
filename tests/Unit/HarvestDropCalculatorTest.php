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
                        // 1万口換算で他系統は33%を85：13：2に分け、得意系統はその2倍。
                        $expected = ['normal' => 2805, 'rare' => 429, 'super_rare' => 66, 'epic' => 100];
                        $tickets = $expected[$slot['rarity']] * ($slot['specialty'] === $specialty ? 2 : 1);
                        $this->assertSame(array_sum($weights) * $tickets, $slot['weight'] * 10_000);
                    } elseif ($slot['rarity'] !== 'normal') {
                        $this->assertGreaterThan($previous[$key], $slot['weight']);
                    }
                    $previous[$key] = $slot['weight'];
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

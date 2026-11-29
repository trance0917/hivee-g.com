<?php

namespace App\Models\Traits;

use App\Services\LevelCalculator;
use Illuminate\Database\Eloquent\Casts\Attribute;

trait HasExperience
{
    public function experienceThresholds(): array
    {
        return config('progression.'.static::PROGRESSION_TABLE);
    }

    protected function expProgressPercent(): Attribute
    {
        return Attribute::get(fn () => LevelCalculator::percent((int) $this->exp, $this->experienceThresholds()));
    }
}

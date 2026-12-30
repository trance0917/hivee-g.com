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
        return Attribute::get(function () {
            $thresholds = $this->experienceThresholds();
            // 必要EXPを満たして素材待ちの間も、村詳細のゲージは満タンを保つ。
            if ($this instanceof \App\Models\Village && isset($thresholds[$this->level + 1])
                && $this->exp >= $thresholds[$this->level + 1]) {
                return 100.0;
            }

            return LevelCalculator::percent((int) $this->exp, $thresholds);
        });
    }
}

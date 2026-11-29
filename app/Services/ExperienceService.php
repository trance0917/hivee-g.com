<?php

namespace App\Services;

use App\Events\ExperienceUpdated;
use App\Models\Character;
use App\Models\Village;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class ExperienceService
{
    /** 目標達成側で報酬の一度限りの確定と一緒に呼ぶ。付与量はサーバー側で決定する。 */
    public function award(Character|Village $target, int $amount): void
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('付与EXPは正の整数を指定してください。');
        }

        DB::transaction(function () use ($target, $amount): void {
            $record = $target->newQuery()->lockForUpdate()->findOrFail($target->getKey());
            $record->exp += $amount;
            $record->level = LevelCalculator::fromExp($record->exp, $record->experienceThresholds());
            $record->save();

            $channel = $record instanceof Character
                ? 'progress.user.'.$record->user_id
                : 'progress.village.'.$record->id;
            event(new ExperienceUpdated($channel));
        });
    }
}

<?php

namespace App\Services;

use App\Events\ExperienceUpdated;
use App\Models\Character;
use App\Models\Notification;
use App\Models\Village;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class ExperienceService
{
    /** 遠征・クエストなどの発生元が同じ報酬を再送しても一度だけ加算する。 */
    public function awardOnce(Character $fairy, string $source, int $reference, int $amount): void
    {
        DB::transaction(function () use ($fairy, $source, $reference, $amount) {
            $fairy->newQuery()->lockForUpdate()->findOrFail($fairy->id);
            $key = ['character_id' => $fairy->id, 'source' => $source, 'source_id' => $reference];
            if (DB::table('character_exp_awards')->where($key)->exists()) {
                return;
            }
            DB::table('character_exp_awards')->insert($key + ['amount' => $amount, 'created_at' => now()]);
            if ($amount > 0) {
                $this->award($fairy, $amount);
            }
        });
    }

    /** 目標達成側で報酬の一度限りの確定と一緒に呼ぶ。付与量はサーバー側で決定する。 */
    public function award(Character|Village $target, int $amount): void
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('付与EXPは正の整数を指定してください。');
        }

        DB::transaction(function () use ($target, $amount): void {
            $record = $target->newQuery()->lockForUpdate()->findOrFail($target->getKey());
            $record->exp += $amount;
            $oldLevel = $record->level;
            $record->level = LevelCalculator::fromExp($record->exp, $record->experienceThresholds());
            $record->save();
            if ($record instanceof Village && $record->level > $oldLevel) {
                Notification::recordVillageLevel($record);
            }

            $channel = $record instanceof Character
                ? 'progress.user.'.$record->user_id
                : 'progress.village.'.$record->id;
            event(new ExperienceUpdated($channel));
        });
    }
}

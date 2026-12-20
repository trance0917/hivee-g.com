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

        $this->apply($target, $amount);
    }

    /** 村行をロックした奉納処理から、素材だけで条件がそろった場合も再判定する。 */
    public function offer(Village $village, array $items, int $amount): void
    {
        SpiritTreeGrowth::record($village, $items);
        $this->apply($village, $amount);
    }

    private function apply(Character|Village $target, int $amount): void
    {
        DB::transaction(function () use ($target, $amount): void {
            $record = $target->newQuery()->lockForUpdate()->findOrFail($target->getKey());
            $oldLevel = $record->level;
            // 奉納以外の村EXPでも、未達の奉納条件や成長上限を飛び越えない。
            if ($record instanceof Village) {
                SpiritTreeGrowth::advance($record, $amount);
                if (! $record->isDirty(['level', 'exp'])) {
                    return;
                }
            } else {
                $record->exp += $amount;
                $record->level = LevelCalculator::fromExp($record->exp, $record->experienceThresholds());
            }
            // どの獲得経路でもレベルアップ後の最大HPまで回復。
            if ($record instanceof Character && $record->level > $oldLevel && $record->hp_units !== null) {
                $record->hp_units = $record->hp_since = null;
            }
            $record->save();
            if ($record instanceof Village && $record->level > $oldLevel) {
                // 成長の節目は奉納者・品目を含めず、一度に複数Lv上がっても通知と同じ一件にまとめる。
                DB::table('spirit_tree_events')->insert([
                    'village_id' => $record->id,
                    'kind' => 'level_up',
                    'importance' => 2,
                    'before_level' => $oldLevel,
                    'after_level' => $record->level,
                    'created_at' => now(),
                ]);
                Notification::recordVillageLevel($record);
            }

            $channel = $record instanceof Character
                ? 'progress.user.'.$record->user_id
                : 'progress.village.'.$record->id;
            event(new ExperienceUpdated($channel));
        });
    }
}

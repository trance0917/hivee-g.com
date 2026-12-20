<?php

namespace App\Services;

use App\Models\Village;
use Illuminate\Support\Facades\DB;

/** 5刻みの成長条件を全村共通の設定と、村に残る奉納実績から判定する。 */
final class SpiritTreeGrowth
{
    public static function nextLevel(Village $village): int
    {
        return (intdiv($village->level, 5) + 1) * 5;
    }

    /** 村をロックした確定処理からのみ呼ぶ。品名・奉納者を問わず同じ枠に積み上げる。 */
    public static function record(Village $village, array $items): void
    {
        $level = self::nextLevel($village);
        if (! isset($village->experienceThresholds()[$level])) {
            return;
        }
        $key = ['village_id' => $village->id, 'level' => $level];
        $saved = DB::table('spirit_tree_progress')->where($key)->lockForUpdate()->value('quantities');
        $quantities = json_decode($saved ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        foreach ($items as $item) {
            $source = $item['source'];
            $rarity = $item['rarity'];
            $quantities[$source][$rarity] = ($quantities[$source][$rarity] ?? 0) + $item['quantity'];
        }
        DB::table('spirit_tree_progress')->upsert(
            [$key + ['quantities' => json_encode($quantities, JSON_THROW_ON_ERROR)]],
            ['village_id', 'level'], ['quantities']
        );
    }

    /** 設定のない節目は通過できる。大量奉納時も途中の条件付きLvを飛び越えさせない。 */
    public static function goals(Village $village, bool $locking = false): array
    {
        $curve = $village->experienceThresholds();
        $next = self::nextLevel($village);
        if (! isset($curve[$next])) {
            return [];
        }
        $settings = DB::table('spirit_tree_requirements')->where('level', '>=', $next)->orderBy('level')
            ->when($locking, fn ($query) => $query->sharedLock())->get();
        if ($settings->isEmpty()) {
            return [];
        }
        $saved = DB::table('spirit_tree_progress')->where(['village_id' => $village->id, 'level' => $next])
            ->when($locking, fn ($query) => $query->sharedLock())->value('quantities');
        $counts = json_decode($saved ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $goals = [];
        foreach ($settings as $setting) {
            $level = (int) $setting->level;
            if (! isset($curve[$level])) {
                continue;
            }
            $rows = [];
            foreach (json_decode($setting->requirements, true, flags: JSON_THROW_ON_ERROR) as $source => $grades) {
                foreach ($grades as $rarity => $required) {
                    if ($required > 0) {
                        $offered = $level === $next ? ($counts[$source][$rarity] ?? 0) : 0;
                        $rows[] = compact('source', 'rarity', 'required', 'offered');
                    }
                }
            }
            if ($rows) {
                $goals[] = ['level' => $level, 'target_exp' => $curve[$level], 'rows' => $rows];
            }
        }

        return $goals;
    }

    public static function current(Village $village): ?array
    {
        $first = self::goals($village)[0] ?? null;

        return $first && $first['level'] === self::nextLevel($village) ? $first : null;
    }

    /** EXPのみで求めた到達可能レベルを、最初の未達条件と精霊樹の上限で制限する。 */
    public static function advance(Village $village, int $amount): void
    {
        $curve = $village->experienceThresholds();
        $max = array_key_last($curve);
        $exp = min($curve[$max], $village->exp + $amount);
        $level = LevelCalculator::fromExp($exp, $curve);
        foreach (self::goals($village, true) as $goal) {
            if ($goal['level'] > $level) {
                break;
            }
            foreach ($goal['rows'] as $row) {
                if ($row['offered'] < $row['required']) {
                    $level = $goal['level'] - 1;
                    $exp = $goal['target_exp'];
                    break 2;
                }
            }
        }
        // 管理者が必要数を変更しても、既に到達済みの村を降格させない。
        $village->level = max($village->level, $level);
        $village->exp = max($village->exp, $exp);
    }
}

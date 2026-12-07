<?php

namespace App\Services;

use App\Models\HarvestExpeditionMember;
use Illuminate\Support\Facades\DB;

final class HuntingMastery
{
    /** 選んだ狩場での現在値。100 bps が1パーセントポイント。 */
    public static function forTarget(int $user, ?int $home, int $target): array
    {
        return [
            'personal_bps' => (int) DB::table('user_hunting_masteries')->where(['user_id' => $user, 'target_id' => $target])->value('mastery_bps'),
            'village_bps' => $home === null ? 0 : (int) DB::table('village_hunting_masteries')->where(['home_id' => $home, 'target_id' => $target])->value('mastery_bps'),
        ];
    }

    /** 収穫と同じ取引で実増分を保存。妖精の遠征履歴を削除しても村民の累積貢献は残る。 */
    public static function record(HarvestExpeditionMember $member, int $target): void
    {
        if ($member->personal_gain_bps !== null) {
            return;
        }
        $member->personal_gain_bps = self::credit('user_hunting_masteries', ['user_id' => $member->user_id, 'target_id' => $target], 100);
        $member->tree_gain_bps = $member->home_id === null ? 0
            : self::credit('village_hunting_masteries', ['home_id' => $member->home_id, 'target_id' => $target], 20);
        if ($member->tree_gain_bps > 0) {
            $key = ['home_id' => $member->home_id, 'user_id' => $member->user_id];
            DB::table('village_mastery_contributions')->insertOrIgnore($key);
            DB::table('village_mastery_contributions')->where($key)->increment('contribution_bps', $member->tree_gain_bps);
        }
        $member->save();
    }

    private static function credit(string $table, array $key, int $increment): int
    {
        DB::table($table)->insertOrIgnore($key);
        $row = DB::table($table)->where($key);
        $current = (int) $row->lockForUpdate()->sole()->mastery_bps;
        $gain = min($increment, 10000 - $current);
        $row->increment('harvest_count', 1, ['mastery_bps' => $current + $gain]);

        return $gain;
    }
}

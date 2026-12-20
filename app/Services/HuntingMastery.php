<?php

namespace App\Services;

use App\Models\HarvestExpeditionMember;
use Illuminate\Support\Facades\DB;

final class HuntingMastery
{
    private const MAX_BPS = 10_000;

    /**
     * 遠征と現地収穫に共通の抽選順。通常枠の後に、加算前の個人・精霊樹を独立に1回ずつ判定する。
     * 村独自品は方式ごとに在庫が異なるため、ここには含めない。
     * @return list<null|'personal'|'tree'>
     */
    public static function drawOrigins(int $baseDraws, int $personalBps, int $treeBps): array
    {
        $origins = array_fill(0, $baseDraws, null);
        foreach (['personal' => $personalBps, 'tree' => $treeBps] as $source => $bps) {
            if ($bps > 0 && random_int(1, self::MAX_BPS) <= $bps) {
                $origins[] = $source;
            }
        }

        return $origins;
    }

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
        // 妖精は出発時の所属村へ加算する。移籍後も今回の貢献先は変えない。
        $member->fill(self::applyGains($member->user_id, $member->home_id, $target, personalBps: 80, treeBps: 10))->save();
    }

    /** GPS収穫の重複を除いた後、報酬付与と同じ取引内で一度だけ呼ぶ。
     * @return array{personal_gain_bps: int, tree_gain_bps: int}
     */
    public static function recordGps(int $user, ?int $home, int $target): array
    {
        return self::applyGains($user, $home, $target, personalBps: 120, treeBps: 30, gps: true);
    }

    /** 妖精と本人が同じ熟練度を育てる。上限までの実増分だけを貢献に数える。 */
    private static function applyGains(int $user, ?int $home, int $target, int $personalBps, int $treeBps, bool $gps = false): array
    {
        $personal = self::credit('user_hunting_masteries', ['user_id' => $user, 'target_id' => $target], $personalBps, $gps);
        $tree = $home === null ? 0
            : self::credit('village_hunting_masteries', ['home_id' => $home, 'target_id' => $target], $treeBps);
        if ($tree > 0) {
            $key = ['home_id' => $home, 'user_id' => $user];
            DB::table('village_mastery_contributions')->insertOrIgnore($key);
            DB::table('village_mastery_contributions')->where($key)->increment('contribution_bps', $tree);
        }

        return ['personal_gain_bps' => $personal, 'tree_gain_bps' => $tree];
    }

    private static function credit(string $table, array $key, int $increment, bool $gps = false): int
    {
        DB::table($table)->insertOrIgnore($key);
        $row = DB::table($table)->where($key);
        $current = (int) $row->lockForUpdate()->sole()->mastery_bps;
        $gain = min($increment, self::MAX_BPS - $current);
        // 100%到達後も現地収穫回数を記録し、公開する探索地図では現地収穫だけのマスを除外できるようにする。
        // 個人の累計回数と現地分は同じ行なので、1回の更新で反映する。
        $counts = ['harvest_count' => 1];
        if ($gps) {
            $counts['gps_harvest_count'] = 1;
        }
        $row->incrementEach($counts, ['mastery_bps' => $current + $gain]);

        return $gain;
    }
}

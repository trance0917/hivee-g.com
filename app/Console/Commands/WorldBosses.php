<?php

namespace App\Console\Commands;

use App\Services\Bosses\Battle;
use App\Services\Bosses\Settlement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class WorldBosses extends Command
{
    protected $signature = 'world:bosses {--batch=100} {--seconds=8}';

    protected $description = '未処理の戦闘、報酬、帰着を開催単位で再開';

    // 空振りでPHPプロセスを起動しない。期限・未払いの索引を1往復で確認する。
    public static function hasDueWork(): bool
    {
        $now = now()->timestamp;

        // MySQL 5.7はWHEREの前にFROMを要する。SQLiteでも同じ1行を起点にする。
        return DB::query()->fromRaw('(SELECT 1) AS clock')->selectRaw('1')
            ->whereExists(DB::table('boss_events')->selectRaw('1')->where('next_at', '<=', $now))
            ->orWhereExists(DB::table('boss_payouts')->selectRaw('1')->whereNull('paid_at'))
            ->orWhereExists(DB::table('boss_sorties')->selectRaw('1')->whereNull('settled_at')->where('returns_at', '<=', $now))
            ->first() !== null;
    }

    public function handle(Battle $battle, Settlement $settle): int
    {
        // 異常な開催を同じ実行内で繰り返さない。重複起動時も行ロック後に期限を再確認。
        $deadline = microtime(true) + max(1, (int) $this->option('seconds'));
        $batch = min(500, max(1, (int) $this->option('batch')));
        $failed = [];
        $skipped = [];
        do {
            $now = now()->timestamp;
            $jobs = [
                'boss_events' => [DB::table('boss_events')->where('next_at', '<=', $now)->orderBy('next_at'), fn ($id) => $battle->tick($id, $now)],
                'boss_payouts' => [DB::table('boss_payouts')->whereNull('paid_at'), fn ($id) => $settle->pay($id)],
                'boss_sorties' => [DB::table('boss_sorties')->whereNull('settled_at')->where('returns_at', '<=', $now)->orderBy('returns_at'), fn ($id) => $settle->arrive($id, $now)],
            ];
            $work = false;
            foreach ($jobs as $table => [$q,$run]) {
                foreach ($q->whereNotIn('id', $failed[$table] ?? [])->whereNotIn('id', $skipped[$table] ?? [])->limit($batch)->pluck('id') as $id) {
                    $work = true;
                    try {
                        // 別ワーカーが担当中の開催は待たずに飛ばす。正しさはDBの行ロックで担保。
                        if ($table === 'boss_events' && DB::getDriverName() === 'mysql') {
                            $key = 'hivee:boss:'.$id;
                            if (! DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$key], false)->acquired) {
                                $skipped[$table][] = $id;

                                continue;
                            }
                            try {
                                $run($id);
                            } finally {
                                DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$key], false);
                            }
                        } else {
                            $run($id);
                        }
                    } catch (\Throwable $e) {
                        report($e);
                        $this->error("$table #$id ".$e->getMessage());
                        $failed[$table][] = $id;
                    }
                }
            }
        } while ($work && microtime(true) < $deadline);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

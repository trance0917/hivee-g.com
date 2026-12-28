<?php

namespace Tests\Feature;

use App\Services\GpsHarvest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Concerns\WorldFixture;
use Tests\TestCase;

/** ユーザー行のロックと実際のH3変換を、ネットワークから隔離した空のテストDBで検証する。 */
final class GpsHarvestRaceTest extends TestCase
{
    use WorldFixture { setUp as prepareWorld; }

    protected function setUp(): void
    {
        if (! getenv('EXPEDITION_TEST_SOCKET')) {
            $this->markTestSkipped('GPS収穫の競合テストは専用MariaDBで単独実行します。');
        }
        $this->prepareWorld();
    }

    public function test_simultaneous_gps_requests_for_different_cells_share_one_wait(): void
    {
        // 異なる端末でマスの境界をまたいでいても、共通の5分があるので成功は片方だけ。
        $cells = [
            '882e6105edfffff' => [34.699549, 135.486715],
            '882e61053bfffff' => [34.699211, 135.495454],
        ];
        foreach (array_keys($cells) as $i => $hex) {
            DB::table('villages')->where('id', $i + 1)->update(['hex_id' => $hex]);
        }
        DB::disconnect();
        $children = [];
        foreach ($cells as $hex => [$lat, $lng]) {
            [$read, $write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $pid = pcntl_fork();
            if ($pid === 0) {
                fclose($write);
                fread($read, 1);
                try {
                    app(GpsHarvest::class)->collect(1, [
                        'latitude' => $lat, 'longitude' => $lng, 'accuracy' => 10,
                        'measured_at' => now()->getTimestampMs(), 'hex_id' => $hex,
                        'request_id' => (string) Str::uuid(),
                    ]);
                    exit(0);
                } catch (HttpExceptionInterface $error) {
                    if ($error->getStatusCode() === 409) {
                        exit(1);
                    }
                    fwrite(STDERR, $error->getMessage());
                    exit(2);
                }
            }
            $this->assertGreaterThan(0, $pid);
            fclose($read);
            $children[$pid] = $write;
        }
        foreach ($children as $write) {
            fwrite($write, '1');
            fclose($write);
        }
        $outcomes = [];
        foreach (array_keys($children) as $pid) {
            pcntl_waitpid($pid, $status);
            $this->assertTrue(pcntl_wifexited($status));
            $outcomes[] = pcntl_wexitstatus($status);
        }
        sort($outcomes);
        $this->assertSame([0, 1], $outcomes);
        $this->assertSame(1, (int) DB::table('user_hunting_masteries')->sum('gps_harvest_count'));
        $this->assertCount(1, json_decode(DB::table('gps_harvest_states')->sole()->cell_cooldowns, true, flags: JSON_THROW_ON_ERROR));
    }
}

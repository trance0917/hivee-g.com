<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;

trait VillageFoundingScenarios
{
    // 実際の解像度8で、中心は別でも周辺の1マスだけが重なる配置。
    private const CENTER_A = '882e6105edfffff';
    private const CENTER_B = '882e610511fffff';
    private const RING_A = ['882e610517fffff', '882e61053bfffff', '882e610533fffff', '882e6105e5fffff', '882e6105e1fffff', '882e6105e9fffff'];
    private const RING_B = ['882e610519fffff', '882e61051dfffff', '882e610515fffff', '882e610517fffff', '882e610513fffff', '882e61051bfffff'];
    private const MAP = '/api/world/villages?selection=1&south=34.69&north=34.71&west=135.48&east=135.50';

    private function prepareLand(): void
    {
        foreach (['farmland' => '農地', 'river' => '川', 'bridge' => '橋', 'shallow_sea' => '浅瀬',
            'mountain' => '山', 'shrine' => '神社', 'temple' => '寺院', 'amusement' => '遊園地'] as $code => $name) {
            DB::table('terrains')->insert([
                'code' => $code, 'name' => $name, 'is_developable' => $code === 'farmland',
                'is_territory_eligible' => ! in_array($code, ['shrine', 'temple', 'amusement'], true),
            ]);
        }
        $outer = array_combine(self::RING_A, ['plain', 'plain', 'shallow_sea', 'mountain', 'mountain', 'mountain']);
        // 地図の取得範囲に中心しか含まれなくても、範囲外の隣接地まで調べる。
        $cells = [self::CENTER_A => 'farmland', self::CENTER_B => 'plain'] + $outer + array_fill_keys(self::RING_B, 'river');
        foreach ($cells as $hex => $code) {
            DB::table('villages')->insert([
                'hex_id' => $hex, 'terrain_code' => $code, 'center_village_id' => null,
                'latitude' => $hex === self::CENTER_A ? 34.6995 : 34.6852, 'longitude' => 135.4867,
            ]);
        }
        foreach ([self::CENTER_A => self::RING_A, self::CENTER_B => self::RING_B] as $center => $neighbors) {
            foreach ($neighbors as $hex) {
                DB::table('village_neighbors')->insert([
                    ['hex_id' => $center, 'neighbor_hex_id' => $hex],
                    ['hex_id' => $hex, 'neighbor_hex_id' => $center],
                ]);
            }
        }
    }

    public function test_selection_limit_does_not_consume_membership_or_first_character_attempts(): void
    {
        // 候補確認を使い切っても、開村とその直後の妖精作成は独立して確定できる。
        $this->freezeSecond();
        $this->prepareLand();
        $this->actingAs(User::create(['name' => '村探し']));
        $url = '/api/villages/'.self::CENTER_A;
        for ($n = 0; $n < 120; $n++) {
            $version = $this->getJson($url.'/selection')->assertOk()->json('version');
        }
        $this->getJson($url.'/selection')->assertStatus(429);
        $this->postJson($url.'/found', ['version' => $version])->assertOk();
        $this->postJson('/api/characters', ['name' => '若葉', 'specialty' => 1])->assertOk()->assertJsonCount(1, 'characters');
        $this->actingAs(User::create(['name' => '入村希望']));
        $this->getJson($url.'/selection')->assertOk()->assertJsonPath('kind', 'join');
        $this->postJson($url.'/join')->assertOk();
    }

    public function test_founding_claims_seven_cells_and_joining_keeps_the_current_mayor(): void
    {
        $this->prepareLand();
        $founder = User::create(['name' => '村長さん']);
        $this->actingAs($founder);
        $url = '/api/villages/'.self::CENTER_A;
        $this->getJson(self::MAP)->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.can_found', true)->assertJsonPath('0.center_hex_id', null);
        $this->postJson($url.'/join')->assertUnprocessable();
        $selection = $this->getJson($url.'/selection')->assertOk()->assertJsonPath('kind', 'found')
            ->assertJsonPath('name', '農地')->assertJsonPath('terrain_name', '農地')->assertJsonCount(7, 'cells')->json();
        $this->assertNull($founder->fresh()->village_id);
        // 中心の農地には加算せず、同じ周辺地形だけ5%ずつ合算する。
        $this->assertEqualsCanonicalizing([
            ['code' => 'plain', 'name' => '平地', 'count' => 2, 'percent' => 10],
            ['code' => 'shallow_sea', 'name' => '浅瀬', 'count' => 1, 'percent' => 5],
            ['code' => 'mountain', 'name' => '山', 'count' => 3, 'percent' => 15],
        ], $selection['bonus_terrains']);
        $input = ['version' => $selection['version'], 'mayor_user_id' => 999, 'cells' => []];
        $this->postJson($url.'/found', $input)->assertOk()->assertJsonPath('user.village_naming_pending', true);
        $home = $founder->fresh()->village;
        $this->assertSame(self::CENTER_A, $home->hex_id);
        $this->assertSame($founder->id, $home->mayor_user_id);
        $this->assertNotNull($home->founded_at);
        $this->assertEqualsCanonicalizing([self::CENTER_A, ...self::RING_A],
            DB::table('villages')->where('center_village_id', $home->id)->pluck('hex_id')->all());
        $this->travel(1)->minute();
        $this->postJson($url.'/found', $input)->assertOk();
        $this->assertEquals($home->founded_at, $home->fresh()->founded_at);
        $this->getJson(self::MAP)->assertOk()->assertJsonPath('0.can_found', false)
            ->assertJsonPath('0.center_hex_id', self::CENTER_A)->assertJsonPath('0.is_developable', true);

        // 周囲マスから選択すると中心に案内する。直接その土地に入村するPOSTは受理しない。
        $outer = '/api/villages/'.self::RING_A[0];
        $home->update(['name' => '山川村']);
        $second = User::create(['name' => '二人目']);
        $this->actingAs($second);
        $info = $this->getJson($outer.'/selection')->assertOk()->assertJsonPath('kind', 'join')
            ->assertJsonPath('hex_id', self::CENTER_A)->assertJsonPath('name', '山川村')->assertJsonPath('mayor_name', '村長さん')
            ->assertJsonPath('residents_count', 1)->assertJsonCount(7, 'cells')->json();
        $this->assertEqualsCanonicalizing($selection['bonus_terrains'], $info['bonus_terrains']);
        $this->postJson($outer.'/join')->assertUnprocessable();
        $this->postJson($url.'/join')->assertOk()->assertJsonPath('user.village_id', $home->id);
        $this->getJson($url)->assertOk()->assertJsonPath('mayor_name', '村長さん')->assertJsonPath('residents_count', 2);
        // 村長が交代した場合、村詳細と村選択はどちらも現在の村長を参照する。
        $home->update(['mayor_user_id' => $second->id]);
        $this->getJson($url)->assertOk()->assertJsonPath('mayor_name', '二人目');
        $this->getJson($outer.'/selection')->assertOk()->assertJsonPath('mayor_name', '二人目');
    }

    public function test_founding_rechecks_neighbor_eligibility_and_terrain_changes_after_preview(): void
    {
        $this->prepareLand();
        $url = '/api/villages/'.self::CENTER_A;
        $this->getJson($url.'/selection')->assertUnauthorized();
        $this->postJson($url.'/found')->assertUnauthorized();
        $this->actingAs(User::create(['name' => '旅人']));
        $version = $this->getJson($url.'/selection')->assertOk()->json('version');
        $this->postJson($url.'/found')->assertUnprocessable();
        $center = DB::table('villages')->where('hex_id', self::CENTER_A);
        $center->update(['is_developable' => false]);
        $this->getJson(self::MAP)->assertJsonPath('0.can_found', false);
        $this->postJson($url.'/found', compact('version'))->assertUnprocessable();
        $center->update(['is_developable' => null]);
        $land = DB::table('villages')->where('hex_id', self::RING_A[1]);
        foreach (['shrine', 'temple', 'amusement'] as $code) {
            $land->update(['terrain_code' => $code]);
            $this->getJson(self::MAP)->assertJsonPath('0.can_found', false);
            $this->postJson($url.'/found', compact('version'))->assertUnprocessable();
        }
        // 周囲の2マスが川でも可。地形の変更前に確認したボーナスのまま確定はできない。
        $land->update(['terrain_code' => 'river']);
        DB::table('villages')->where('hex_id', self::RING_A[0])->update(['terrain_code' => 'river']);
        $this->getJson(self::MAP)->assertJsonPath('0.can_found', true);
        $this->postJson($url.'/found', compact('version'))->assertConflict();
        $version = $this->getJson($url.'/selection')->assertOk()
            ->assertJsonFragment(['code' => 'river', 'count' => 2, 'percent' => 10])->json('version');
        $land->update(['is_territory_eligible' => false]);
        $this->getJson(self::MAP)->assertJsonPath('0.can_found', false);
        $this->postJson($url.'/found', compact('version'))->assertUnprocessable();
        $land->update(['is_territory_eligible' => null]);
        DB::table('village_neighbors')->where(['hex_id' => self::CENTER_A, 'neighbor_hex_id' => self::RING_A[0]])->delete();
        $this->getJson(self::MAP)->assertJsonPath('0.can_found', false);
        $this->postJson($url.'/found', compact('version'))->assertUnprocessable();
        $this->assertNull($center->value('center_village_id'));
    }

    public function test_overlapping_previews_cannot_claim_the_same_outer_cell_twice(): void
    {
        $this->prepareLand();
        $first = User::create(['name' => '先発']);
        $second = User::create(['name' => '後発']);
        $a = '/api/villages/'.self::CENTER_A;
        $b = '/api/villages/'.self::CENTER_B;
        // 両方の確認画面が開いた後、先に確定した村の領域を保護し、二人目には何も残さない。
        $one = $this->actingAs($first)->getJson($a.'/selection')->assertOk()->json('version');
        $two = $this->actingAs($second)->getJson($b.'/selection')->assertOk()->json('version');
        $this->actingAs($first)->postJson($a.'/found', ['version' => $one])->assertOk();
        $this->actingAs($second)->postJson($b.'/found', ['version' => $two])->assertConflict();
        $this->postJson($a.'/found', ['version' => $one])->assertConflict();
        $this->assertNull($second->fresh()->village_id);
        $this->assertDatabaseHas('villages', ['hex_id' => self::CENTER_B, 'center_village_id' => null, 'mayor_user_id' => null]);
        $this->assertSame(1, DB::table('villages')->whereIn('hex_id', self::RING_B)->whereNotNull('center_village_id')->count());
    }

    public function test_simultaneous_foundings_with_one_shared_outer_cell_only_claim_the_winning_seven_cells(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('同時開村の検証にはpcntlを使用します。');
        }

        // 両者が開村できる同じ時点で地形構成を確認し、確定のPOSTだけを競合させる。
        $this->prepareLand();
        $requests = [];
        foreach ([self::CENTER_A => '東の開拓者', self::CENTER_B => '西の開拓者'] as $hex => $name) {
            $user = User::create(['name' => $name]);
            $version = $this->actingAs($user)->getJson('/api/villages/'.$hex.'/selection')->assertOk()->json('version');
            $requests[$hex] = [$user->id, $version];
        }

        // 同時命名テストと同様、SQLiteは共有できる一時ファイル、MySQLはテスト専用ソケットで接続する。
        $file = null;
        if (DB::connection()->getDriverName() === 'sqlite') {
            $file = tempnam(sys_get_temp_dir(), 'hivee-founding-');
            DB::statement('VACUUM INTO ?', [$file]);
            config(['database.connections.sqlite.database' => $file, 'database.connections.sqlite.transaction_mode' => 'IMMEDIATE']);
        }
        DB::purge();
        $workers = [];
        try {
            foreach ($requests as $hex => [$id, $version]) {
                [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
                $pid = pcntl_fork();
                if ($pid === 0) {
                    fclose($parent);
                    // 先に作った子の親側ソケットを継承すると、中断したテストで相互に終了待ちになる。
                    foreach ($workers as [, $inherited]) {
                        fclose($inherited);
                    }
                    try {
                        $this->actingAs(User::findOrFail($id));
                        // それぞれが独立した接続で本人を読み込んでから同時に確定する。
                        fwrite($child, '1');
                        if (fread($child, 1) !== '1') {
                            exit(1);
                        }
                        $response = $this->postJson('/api/villages/'.$hex.'/found', ['version' => $version]);
                        fwrite($child, (string) $response->status());
                        exit(0);
                    } catch (\Throwable $e) {
                        fwrite(STDERR, $e->getMessage());
                        exit(1);
                    }
                }
                $this->assertGreaterThan(0, $pid);
                fclose($child);
                $workers[$hex] = [$pid, $parent];
            }
            foreach ($workers as [, $pipe]) {
                $this->assertSame('1', fread($pipe, 1));
            }
            foreach ($workers as [, $pipe]) {
                fwrite($pipe, '1');
            }
            $results = [];
            foreach ($workers as $hex => [$pid, $pipe]) {
                $results[$hex] = (int) stream_get_contents($pipe);
                fclose($pipe);
                pcntl_waitpid($pid, $status);
                unset($workers[$hex]);
                $this->assertTrue(pcntl_wifexited($status));
                $this->assertSame(0, pcntl_wexitstatus($status));
            }

            $this->assertEqualsCanonicalizing([200, 409], array_values($results));
            $winner = array_search(200, $results, true);
            $loser = array_search(409, $results, true);
            $home = DB::table('villages')->where('hex_id', $winner)->first();
            $this->assertSame($requests[$winner][0], (int) $home->mayor_user_id);
            $this->assertSame((int) $home->id, User::findOrFail($requests[$winner][0])->village_id);
            $this->assertNull(User::findOrFail($requests[$loser][0])->village_id);
            // 勝った村だけで7マス全部を占有し、敗れた村の残り6マスは空き地のままにする。
            $ring = $winner === self::CENTER_A ? self::RING_A : self::RING_B;
            $this->assertEqualsCanonicalizing([$winner, ...$ring],
                DB::table('villages')->where('center_village_id', $home->id)->pluck('hex_id')->all());
            $this->assertDatabaseHas('villages', ['hex_id' => $loser, 'mayor_user_id' => null, 'founded_at' => null]);
            $this->assertSame(6, DB::table('villages')->whereNull('center_village_id')->count());
        } finally {
            // 接続失敗など準備段階で打ち切った場合も、待機を解除してから一時DBを片付ける。
            foreach ($workers as [$pid, $pipe]) {
                fclose($pipe);
                pcntl_waitpid($pid, $status);
            }
            DB::disconnect();
            if ($file !== null) {
                unlink($file);
            }
        }
    }
}

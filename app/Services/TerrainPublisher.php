<?php

namespace App\Services;

use App\Models\Terrain;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

/** HTTP要求では実行しない。公開する属性は必ず明示し、村の状態はファイルに入れない。 */
final class TerrainPublisher
{
    private const JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public function __construct(private readonly string $directory, private readonly string $state) {}

    public static function local(): self
    {
        // 試験用DBから開発用の公開ファイルを上書きしない。
        if (app()->runningUnitTests()) {
            $path = storage_path('framework/testing/terrain-'.getmypid());
            return new self($path.'/public', $path.'/state');
        }
        return new self(public_path('game-data/terrain'), storage_path('app/terrain-publish'));
    }

    public function pending(): bool
    {
        return is_file($this->state.'/pending');
    }

    /** 一括更新のコミット後に印だけを残す。生成中に付いた新しい印は次の実行に回す。 */
    public function changed(): void
    {
        DB::afterCommit(function () {
            if ($this->pending()) {
                return;
            }
            File::ensureDirectoryExists($this->state);
            if (!touch($this->state.'/pending')) {
                throw new RuntimeException('地形の更新を予約できませんでした。');
            }
        });
    }

    public function publish(bool $onlyPending = false): ?array
    {
        File::ensureDirectoryExists($this->state);
        $lock = fopen($this->state.'/lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('地形の生成ロックを取得できませんでした。');
        }
        try {
            clearstatcache();
            if ($onlyPending && !$this->needsPublish()) {
                return null;
            }
            // クラッシュ時にも次のスケジューラーが再実行できるよう、生成中の印を別に残す。
            touch($this->state.'/running');
            if ($this->pending()) {
                unlink($this->state.'/pending');
            }
            File::ensureDirectoryExists($this->directory);
            $manifest = $this->generate();
            unlink($this->state.'/running');
            return $manifest;
        } catch (Throwable $e) {
            touch($this->state.'/pending');
            throw $e;
        } finally {
            fclose($lock);
        }
    }

    public function needsPublish(): bool
    {
        return $this->pending() || is_file($this->state.'/running');
    }

    private function generate(): array
    {
        $path = $this->directory.'/manifest.json';
        $old = is_file($path) ? json_decode(file_get_contents($path), true) : null;
        $existing = collect($old['files'] ?? [])->keyBy('file');
        $time = now()->utc()->toISOString();
        $files = [];
        $emit = function (string $type, string $region, array $rows) use (&$files, $existing, $time) {
            $raw = json_encode($rows, self::JSON);
            $hash = hash('sha256', $raw);
            $filename = "{$type}-{$region}-{$hash}.json.gz";
            $target = $this->directory.'/'.$filename;
            // ハッシュは展開後のUTF-8。Webサーバーによる自動展開とネイティブの両方で一致する。
            $compressed = gzencode($raw, 9);
            if ($compressed === false) {
                throw new RuntimeException('地形ファイルの圧縮に失敗しました。');
            }
            if (!is_file($target) || file_get_contents($target) !== $compressed) {
                $this->replace($target, $compressed);
            }
            $files[] = [
                'type' => $type, 'region' => $region, 'version' => $hash, 'file' => $filename,
                'updated_at' => $existing->get($filename)['updated_at'] ?? $time,
                'size' => strlen($compressed), 'raw_size' => strlen($raw), 'count' => count($rows),
                'checksum' => 'sha256:'.$hash,
            ];
        };

        // 同じ読取スナップショットからマスタと各地域を確定。都道府県未分類も漏らさない。
        DB::transaction(function () use ($emit) {
            $master = DB::table('terrains')->orderBy('code')
                ->get(['code', 'name', 'color', 'can_pass', 'is_developable', 'is_territory_eligible'])
                ->map(fn ($t) => [
                    'code' => $t->code, 'name' => $t->name, 'color' => $t->color,
                    'can_pass' => (bool) $t->can_pass, 'is_developable' => (bool) $t->is_developable,
                    'is_territory_eligible' => (bool) $t->is_territory_eligible,
                    'settlement_locked' => Terrain::prohibitsSettlement($t->code),
                ]);
            if ($master->isEmpty()) {
                throw new RuntimeException('地形マスタが空です。');
            }
            $emit('terrains', 'global', $master->all());
            $known = $master->keyBy('code');
            foreach (DB::table('villages')->distinct()->orderBy('prefecture_id')->pluck('prefecture_id') as $prefecture) {
                $rows = DB::table('villages')->where('prefecture_id', $prefecture)
                    ->orderBy('hex_id')->get(['hex_id', 'terrain_code']);
                foreach ($rows as $row) {
                    if (!$known->has($row->terrain_code) || !preg_match('/^88[0-9a-f]{13}$/D', $row->hex_id)) {
                        throw new RuntimeException('配信用のマス・地形が不正です。'.$row->hex_id);
                    }
                }
                $emit('cells', $prefecture === null ? 'unassigned' : 'jp-'.$prefecture, $rows->all());
            }
        });

        // 内容と分割方法だけで版を決める。旧版はダウンロード中の端末のため残す。
        $version = hash('sha256', json_encode(array_column($files, 'file'), self::JSON));
        $manifest = ['schema' => 1, 'version' => $version,
            'updated_at' => ($old['version'] ?? null) === $version ? ($old['updated_at'] ?? $time) : $time,
            'files' => $files];
        if ($manifest !== $old) {
            $this->replace($path, json_encode($manifest, self::JSON));
        }
        return $manifest;
    }

    /** 同一ディレクトリで書き切ってから公開名に入れ替える。manifest は必ず最後。 */
    private function replace(string $target, string $data): void
    {
        $tmp = $this->directory.'/.'.bin2hex(random_bytes(12)).'.tmp';
        try {
            if (file_put_contents($tmp, $data) !== strlen($data) || !rename($tmp, $target)) {
                throw new RuntimeException('地形ファイルを公開できませんでした。');
            }
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }
}

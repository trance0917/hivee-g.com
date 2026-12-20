<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Finder\Finder;
use Throwable;
use ZipArchive;

#[Signature('project:dump')]
#[Description('開発資料・ソース・定義・静的素材のみを共有用ZIPに保存する')]
class ProjectDump extends Command
{
    // database/ や public/ の丸ごと収録は避ける。SQLite本体、アップロード、キャッシュ、ビルド出力は共有しない。
    private const FOLDERS = [
        'app', 'config', 'docs', 'resources', 'routes', 'tests',
        'database/factories', 'database/migrations', 'database/seeders',
        'public/assets', 'public/world-notices',
    ];

    private const FILES = [
        'AGENTS.md', 'README.md', 'artisan', 'composer.json', 'composer.lock', 'package.json', 'package-lock.json',
        'tsconfig.json', 'vite.config.js', 'phpunit.xml', 'bootstrap/app.php', 'bootstrap/providers.php',
        // 初期マスタのSQLとJSONだけを明示し、別途置かれたDBダンプは対象にしない。
        'database/schema/current_schema.sql', 'database/data/2026_11_30_terrain_harvest.json',
        'database/data/2026_12_01_terrain_epics.sql', 'database/data/2026_12_08_harvest_descriptions.json',
        // 地図出力のテストが読むソースだけを含める。転送用JSONと復旧SQLは収録しない。
        'database/export-world-map.mjs',
        'public/index.php', 'public/favicon.ico', 'public/robots.txt',
    ];

    public function handle(): int
    {
        $path = storage_path('project-dump_'.now()->format('Ymd_His').'_'.bin2hex(random_bytes(4)).'.zip');
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            $this->error('共有用ZIPを開けませんでした。');

            return self::FAILURE;
        }

        try {
            foreach (self::FILES as $file) {
                if (is_file(base_path($file))) {
                    $this->add($zip, $file);
                }
            }
            foreach (self::FOLDERS as $folder) {
                $dir = base_path($folder);
                if (! is_dir($dir) || is_link($dir)) {
                    continue;
                }
                // Finderは既定でディレクトリリンクをたどらない。ファイルリンクと古い配布物も除外する。
                $files = (new Finder)->files()->in($dir)->ignoreDotFiles(true)
                    ->name('/\.(?:php|ts|tsx|js|mjs|css|md|html|png|webp|jpe?g|svg|glb|mp3)$/i');
                foreach ($files as $file) {
                    $this->add($zip, $folder.'/'.$file->getRelativePathname());
                }
            }
            if (! $zip->close() || ! chmod($path, 0600)) {
                throw new RuntimeException('共有用ZIPを保存できませんでした。');
            }
        } catch (Throwable $error) {
            unset($zip);
            if (is_file($path)) {
                unlink($path);
            }
            $this->error('ZIP作成失敗: '.$error->getMessage());

            return self::FAILURE;
        }

        $this->info("作成成功: $path");

        return self::SUCCESS;
    }

    private function add(ZipArchive $zip, string $file): void
    {
        // 親ディレクトリごとリンクに差し替えられている場合も実体を取り込まない。
        $source = str_replace('/', DIRECTORY_SEPARATOR, base_path($file));
        if (is_link($source) || realpath($source) !== $source) {
            return;
        }
        if (! $zip->addFile($source, str_replace('\\', '/', $file))) {
            throw new RuntimeException('ファイルを収録できませんでした。'.$file);
        }
    }
}

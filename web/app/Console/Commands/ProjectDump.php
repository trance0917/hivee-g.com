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
    // ZIP 内もリポジトリと同じ配置にし、親階層の共有対象は資料だけに限定する。
    // database/ や public/ の丸ごと収録は避ける。SQLite本体、アップロード、キャッシュ、ビルド出力は共有しない。
    private const FOLDERS = [
        'web/app', 'web/config', 'docs', 'web/resources', 'web/routes', 'web/tests',
        'web/database/factories', 'web/database/migrations', 'web/database/seeders',
        'web/public/assets', 'web/public/world-notices',
    ];

    private const FILES = [
        'AGENTS.md', 'README.md', 'web/artisan', 'web/composer.json', 'web/composer.lock', 'web/package.json', 'web/package-lock.json',
        'web/tsconfig.json', 'web/vite.config.js', 'web/phpunit.xml', 'web/bootstrap/app.php', 'web/bootstrap/providers.php',
        // 初期マスタのSQLとJSONだけを明示し、別途置かれたDBダンプは対象にしない。
        'web/database/schema/current_schema.sql', 'web/database/data/2026_11_30_terrain_harvest.json',
        'web/database/data/2026_12_01_terrain_epics.sql', 'web/database/data/2026_12_08_harvest_descriptions.json',
        // 地図出力のテストが読むソースだけを含める。転送用JSONと復旧SQLは収録しない。
        'web/database/export-world-map.mjs',
        'web/public/index.php', 'web/public/favicon.ico', 'web/public/robots.txt',
    ];

    public function handle(): int
    {
        $path = storage_path('project-dump_'.now()->format('Ymd_His').'_'.bin2hex(random_bytes(4)).'.zip');
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            $this->error('共有用ZIPを開けませんでした。');

            return self::FAILURE;
        }

        $root = dirname(base_path());
        try {
            foreach (self::FILES as $file) {
                if (is_file($root.'/'.$file)) {
                    $this->add($zip, $file);
                }
            }
            foreach (self::FOLDERS as $folder) {
                $dir = $root.'/'.$folder;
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
        $source = str_replace('/', DIRECTORY_SEPARATOR, dirname(base_path()).'/'.$file);
        if (is_link($source) || realpath($source) !== $source) {
            return;
        }
        if (! $zip->addFile($source, str_replace('\\', '/', $file))) {
            throw new RuntimeException('ファイルを収録できませんでした。'.$file);
        }
    }
}

<?php

namespace Tests\Feature;

use Symfony\Component\Filesystem\Filesystem;
use Tests\TestCase;
use ZipArchive;

final class ProjectDumpTest extends TestCase
{
    public function test_shared_archive_only_contains_project_sources_and_schema(): void
    {
        // 本物の設定・画像・DBを読み込まずに、共有フォルダとリンクの境界を検証する。
        $root = sys_get_temp_dir().'/hivee-dump-'.bin2hex(random_bytes(8));
        $fs = new Filesystem;
        // 地図生成コードは共有し、実際の地図とプレイ記録のバックアップは共有しない。
        $included = ['AGENTS.md', 'web/database/export-world-map.mjs', 'README.md', 'web/composer.lock', 'web/package-lock.json', 'docs/API.md', 'web/tests/test.php',
            'web/database/schema/current_schema.sql', 'web/database/data/2026_12_01_terrain_epics.sql', 'web/public/assets/images/boss.glb'];
        // モバイル側のファイルや親ディレクトリの設定も収録しない。
        $excluded = ['.env', 'ios/App.swift', 'android/Main.kt', 'web/storage/app/private/world-map.json', 'web/storage/app/private/play-backups/hivee.sql',
            'web/.env', 'web/database/database.sqlite', 'web/database/backup.sql', 'web/bootstrap/cache/config.php',
            'web/public/build/app.js', 'web/storage/app/public/avatar.png', 'web/public/assets/images/old.zip', 'docs/.env.local',
            'web/database/data/backup.sql', 'web/resources/js/old.bk'];
        try {
            foreach (array_merge($included, $excluded) as $file) {
                $fs->dumpFile($root.'/'.$file, $file);
            }
            $fs->symlink($root.'/web/storage/app/public', $root.'/web/public/storage');
            $fs->symlink($root.'/web/.env', $root.'/docs/link.md');
            $this->app->setBasePath($root.'/web');
            $this->app->useStoragePath($root.'/web/storage');
            $this->artisan('project:dump')->assertSuccessful();
            $paths = glob($root.'/web/storage/project-dump_*.zip');
            $this->assertCount(1, $paths);
            $this->assertSame(0600, fileperms($paths[0]) & 0777);
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($paths[0]));
            $this->assertSame(count($included), $zip->numFiles);
            foreach ($included as $file) {
                $this->assertSame($file, $zip->getFromName($file));
            }
            $zip->close();
        } finally {
            $fs->remove($root);
        }
    }
}

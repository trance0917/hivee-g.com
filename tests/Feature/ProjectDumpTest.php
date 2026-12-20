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
        $included = ['database/export-world-map.mjs', 'README.md', 'composer.lock', 'package-lock.json', 'docs/API.md', 'tests/test.php',
            'database/schema/current_schema.sql', 'database/data/2026_12_01_terrain_epics.sql', 'public/assets/images/boss.glb'];
        $excluded = ['storage/app/private/world-map.json', 'storage/app/private/play-backups/hivee.sql',
            '.env', 'database/database.sqlite', 'database/backup.sql', 'bootstrap/cache/config.php',
            'public/build/app.js', 'storage/app/public/avatar.png', 'public/assets/images/old.zip', 'docs/.env.local',
            'database/data/backup.sql', 'resources/js/old.bk'];
        try {
            foreach (array_merge($included, $excluded) as $file) {
                $fs->dumpFile($root.'/'.$file, $file);
            }
            $fs->symlink($root.'/storage/app/public', $root.'/public/storage');
            $fs->symlink($root.'/.env', $root.'/docs/link.md');
            $this->app->setBasePath($root);
            $this->app->useStoragePath($root.'/storage');
            $this->artisan('project:dump')->assertSuccessful();
            $paths = glob($root.'/storage/project-dump_*.zip');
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

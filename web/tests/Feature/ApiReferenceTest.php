<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class ApiReferenceTest extends TestCase
{
    public function test_game_and_settings_api_routes_match_reference_tables(): void
    {
        // API 仕様は Web・iOS・Android 共通のため Laravel の一階層上に置く。
        // 表の先頭列だけを契約一覧とする。サンプル本文やHorizon等の管理パッケージは数えない。
        preg_match_all('~^\| `([A-Z]+ /(?:settings/)?api/[^\x60 ]+)` \|~m', file_get_contents(dirname(base_path()).'/docs/API.md'), $matches);
        $documented = $matches[1];
        $registered = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/') && ! str_starts_with($uri, 'settings/api/')) {
                continue;
            }
            // 村のルートバインディングは公開仕様でH3 IDを表す {hex} と書く。
            $path = str_replace('{village}', '{hex}', $uri);
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $registered[] = "$method /$path";
            }
        }

        $this->assertNotEmpty($registered);
        $this->assertSame([], array_diff($registered, $documented), 'API.md にないルート');
        $this->assertSame([], array_diff($documented, $registered), '現在のルートにない記述');
        $this->assertSame(array_unique($documented), $documented, 'API.md の重複');
    }
}

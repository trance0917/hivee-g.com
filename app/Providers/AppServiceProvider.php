<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;
use SocialiteProviders\Manager\SocialiteWasCalled;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // 開村・経験値・フラグ変更では地形を再生成しない。一括SQLは編集側で一度だけ予約する。
        $mark = static fn () => \App\Services\TerrainPublisher::local()->changed();
        \App\Models\Village::saved(static function ($cell) use ($mark) {
            if ($cell->wasRecentlyCreated || $cell->wasChanged(['hex_id', 'terrain_code', 'prefecture_id'])) {
                $mark();
            }
        });
        \App\Models\Village::deleted($mark);
        \App\Models\Terrain::saved(static function ($terrain) use ($mark) {
            if ($terrain->wasRecentlyCreated || $terrain->wasChanged(['code', 'name', 'color', 'can_pass', 'is_developable', 'is_territory_eligible'])) {
                $mark();
            }
        });
        \App\Models\Terrain::deleted($mark);

        // 両画面に、実際に配置されている精霊樹GLBの段階だけを渡す。
        View::composer(['app', 'settings.spirit-tree-sizes'], function (BladeView $view) {
            $stages = array_filter(range(1, 10), fn (int $stage) => is_file(public_path("assets/images/trees/stage-{$stage}.glb")));
            $view->with('modelStages', array_values($stages));
        });

        // 通常チャットの現在地更新でメッセージの送信枠を使わない。
        RateLimiter::for('chat-location', fn (Request $request) => Limit::perMinute(30)->by($request->user()->id));

        Event::listen(function (SocialiteWasCalled $event) {
            $event->extendSocialite('line', \SocialiteProviders\Line\Provider::class);
        });
    }
}

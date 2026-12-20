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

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

        // 複数の村に届くシャウトは、2種類を合わせて1アカウントあたり毎分3回。
        RateLimiter::for('chat-shout', fn (Request $request) => in_array($request->input('type'), ['shout_3', 'shout_6'], true)
            ? Limit::perMinute(3)->by($request->user()->id)
            : Limit::none());

        Event::listen(function (SocialiteWasCalled $event) {
            $event->extendSocialite('line', \SocialiteProviders\Line\Provider::class);
        });
    }
}

<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Services\CharacterArrivals;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
Schedule::command('telescope:prune --hours=24')->daily();
// 即時配布とは別に、予約・毎週分を1分ごとに確認する。
Schedule::call(fn () => app(\App\Services\OperatorGifts::class)->runDue())
    ->name('gifts:publish')->everyMinute()->withoutOverlapping(5);
// 期限の判定は購入時にも行う。定期実行は未ログインの残高を少しずつ整理する。
Schedule::call(fn () => \App\Services\ShopWallet::expireDue())->name('shop:expire-coins')->everyMinute()->withoutOverlapping(5);
// 配信時にも期限を判定する。ブラウザの強制終了などで残った一時データだけを削除する。
Schedule::call(fn () => \Illuminate\Support\Facades\DB::table('chat_locations')
    ->where('expires_at', '<=', now())->delete())->name('chat:expire-locations')->everyMinute();
// 対象の有無だけ軽く確認し、重い回の処理は収穫時計から切り離す。
Schedule::command('world:bosses')->everyTenSeconds()
    ->when(fn () => \App\Console\Commands\WorldBosses::hasDueWork())->runInBackground();
Schedule::command('world:send-notification-emails')->everyMinute()->withoutOverlapping()->runInBackground();
// 廃村は期限を過ぎた中心ごとに処理し、通常の移動・収穫時計を待たせない。
Artisan::command('villages:disband-due', function () {
    $result = \App\Services\VillageDisbandment::runDue();
    $this->info('廃村 '.$result['disbanded'].' 件');
    if ($result['failed']) {
        $this->error('廃村処理に失敗 '.$result['failed'].' 件');

        return 1;
    }

    return 0;
})->purpose('村人が0人のまま7日経過した村を解放する');
Schedule::command('villages:disband-due')->everyMinute()->withoutOverlapping(10)->runInBackground();
Schedule::call(fn () => CharacterArrivals::settle())->name('characters:arrive')->everySecond();
Schedule::call(fn () => app(\App\Services\ExpeditionClock::class)->settle())->name('harvest:advance')->everySecond();

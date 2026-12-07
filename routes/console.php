<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Services\CharacterArrivals;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
Schedule::command('telescope:prune --hours=24')->daily();
Schedule::command('world:send-notification-emails')->everyMinute()->withoutOverlapping()->runInBackground();
Schedule::call(fn () => CharacterArrivals::settle())->name('characters:arrive')->everySecond();
Schedule::call(fn () => app(\App\Services\ExpeditionClock::class)->settle())->name('harvest:advance')->everySecond();

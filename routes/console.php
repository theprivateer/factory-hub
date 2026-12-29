<?php

use App\Actions\Connections\ClearUnusedClients;
use App\Actions\Uploads\ClearAbandonedUploads;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// UTC, so daylight saving never runs it twice or not at all. The hour doesn't matter: it only takes what's a day old.
Schedule::call(fn () => app(ClearAbandonedUploads::class)->handle())
    ->dailyAt('03:00')
    ->name('clear-abandoned-uploads');

Schedule::call(fn () => app(ClearUnusedClients::class)->handle())
    ->dailyAt('03:15')
    ->name('clear-unused-clients');

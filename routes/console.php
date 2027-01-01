<?php

use App\Actions\Connections\ClearUnusedClients;
use App\Actions\GitHub\ClearOldDeliveries;
use App\Actions\GitHub\GitHubApp;
use App\Actions\Uploads\ClearAbandonedUploads;
use App\Models\GitHubDelivery;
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

Schedule::call(fn () => app(ClearOldDeliveries::class)->handle())
    ->dailyAt('03:30')
    ->name('clear-old-github-deliveries');

// Failed jobs are kept as long as the deliveries they're for: 30 days.
Schedule::command('queue:prune-failed', ['--hours' => GitHubDelivery::KEPT_DAYS * 24])
    ->dailyAt('03:45')
    ->name('prune-failed-jobs');

// Skipped when Hub has no GitHub App to read as. With only one of its two settings it runs, and fails, to say so.
Schedule::command('github:catch-up')
    ->hourlyAt(20)
    ->name('catch-up-pull-requests')
    ->withoutOverlapping(60)
    ->skip(fn (GitHubApp $gitHub): bool => $gitHub->isNotSetUp());

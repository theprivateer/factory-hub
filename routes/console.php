<?php

use App\Actions\Connections\ClearUnusedClients;
use App\Actions\GitHub\ClearOldDeliveries;
use App\Actions\GitHub\GitHubApp;
use App\Actions\Uploads\ClearAbandonedUploads;
use App\Actions\Uploads\CopyUploads;
use App\Models\GitHubDelivery;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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

// Backups (config/backup.php), only with a disk to put them on. The hourly one is the database alone.
if (config('backup.backup.destination.disks') !== []) {
    Schedule::command('backup:clean')
        ->dailyAt('15:00')
        ->name('clear-old-backups');

    Schedule::command('backup:clean', ['--config=backup.hourly'])
        ->dailyAt('15:05')
        ->name('clear-old-database-backups');

    Schedule::command('backup:run')
        ->dailyAt('15:30')
        ->name('back-up-hub')
        ->withoutOverlapping(120);

    Schedule::command('backup:run', ['--only-db', '--config=backup.hourly'])
        ->hourlyAt(40)
        ->name('back-up-database')
        ->withoutOverlapping(60);

    Schedule::command('backup:monitor')
        ->dailyAt('23:00')
        ->name('check-backups');
}

// The copy of uploaded files (docs/backups.md), only with files in R2 and a backup disk: files on this server are in the
// nightly backup. It's after that backup, so every upload in its database has had a chance to be copied. It needs no
// overlap lock: two at once can only write the same checked bytes to the same path. So a long first run can't outlast a
// lock, and a killed run leaves none behind.
if (CopyUploads::isOn()) {
    Schedule::command('upload:back-up')
        ->dailyAt('16:25')
        ->name('back-up-uploads');
}

// Keep it last, so that a minute's other tasks come first. Backups do nothing in maintenance mode, and neither does this,
// so that the missed pings say so.
if ($heartbeatUrl = config('hub.heartbeat_url')) {
    Schedule::call(function (): void {
        DB::select('select 1');
    })
        ->everyMinute()
        ->name('heartbeat')
        ->pingOnSuccess($heartbeatUrl);
}

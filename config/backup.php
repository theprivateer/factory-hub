<?php

use Spatie\Backup\Notifications\Notifiable;
use Spatie\Backup\Notifications\Notifications\BackupHasFailedNotification;
use Spatie\Backup\Notifications\Notifications\BackupWasSuccessfulNotification;
use Spatie\Backup\Notifications\Notifications\CleanupHasFailedNotification;
use Spatie\Backup\Notifications\Notifications\CleanupWasSuccessfulNotification;
use Spatie\Backup\Notifications\Notifications\HealthyBackupWasFoundNotification;
use Spatie\Backup\Notifications\Notifications\UnhealthyBackupWasFoundNotification;
use Spatie\Backup\Tasks\Cleanup\Strategies\DefaultStrategy;
use Spatie\Backup\Tasks\Monitor\HealthChecks\MaximumAgeInDays;
use Spatie\Backup\Tasks\Monitor\HealthChecks\MaximumStorageInMegabytes;

/*
 * Backups (spatie/laravel-backup, docs/backups.md): each night the database, the Passport keys and the files kept on
 * this server, and each hour the database alone, with `--config=backup.hourly`. Without BACKUP_DISK nothing is
 * scheduled (routes/console.php), and without BACKUP_ARCHIVE_PASSWORD no backup is made (AppServiceProvider).
 */
$disks = array_filter([env('BACKUP_DISK')]);

// The package checks the addresses as Artisan builds its commands, so a wrong one would stop every command, migrate and
// the scheduler included. A wrong BACKUP_MAIL_TO sends nothing instead.
$mailTo = filter_var(env('BACKUP_MAIL_TO'), FILTER_VALIDATE_EMAIL) ?: null;
$problems = $mailTo === null ? [] : ['mail'];

$maxMegabytes = 2000;
$hourlyMaxMegabytes = 1000;

$config = [

    'backup' => [
        // The folder on the disk. Clearing only looks in its own.
        'name' => 'hub',

        'source' => [
            'files' => [
                'include' => [
                    storage_path('app/private'),
                    storage_path('oauth-private.key'),
                    storage_path('oauth-public.key'),
                ],

                // Unfinished uploads are deleted as Hub runs, and a file that goes while being zipped fails the backup.
                'exclude' => [
                    storage_path('app/private/files/incoming'),
                ],

                'follow_links' => false,

                'ignore_unreadable_directories' => false,

                // Not resolved with realpath(), as the paths above aren't: on a server where storage is a link, the
                // zip would then hold the server's own paths.
                'relative_path' => storage_path(),
            ],

            'databases' => [
                env('DB_CONNECTION', 'pgsql'),
            ],
        ],

        'database_dump_compressor' => null,

        'database_dump_file_timestamp_format' => null,

        'database_dump_filename_base' => 'database',

        'database_dump_file_extension' => '',

        'destination' => [
            'compression_method' => ZipArchive::CM_DEFAULT,

            'compression_level' => 9,

            'filename_prefix' => '',

            'disks' => $disks,

            'continue_on_failure' => false,
        ],

        'temporary_directory' => storage_path('app/backup-temp'),

        'password' => env('BACKUP_ARCHIVE_PASSWORD'),

        'encryption' => 'aes256',

        'verify_backup' => true,

        'tries' => 1,

        'retry_delay' => 0,
    ],

    'notifications' => [
        'notifications' => [
            BackupHasFailedNotification::class => $problems,
            UnhealthyBackupWasFoundNotification::class => $problems,
            CleanupHasFailedNotification::class => $problems,
            BackupWasSuccessfulNotification::class => [],
            HealthyBackupWasFoundNotification::class => [],
            CleanupWasSuccessfulNotification::class => [],
        ],

        'notifiable' => Notifiable::class,

        'mail' => [
            // Never sent to, as $problems is then empty: the package only needs an address.
            'to' => $mailTo ?? 'nobody@example.com',

            'from' => [
                'address' => filter_var(env('MAIL_FROM_ADDRESS'), FILTER_VALIDATE_EMAIL) ?: 'hello@example.com',
                'name' => env('MAIL_FROM_NAME', 'Hub'),
            ],
        ],

        'slack' => [
            'webhook_url' => '',
            'channel' => null,
            'username' => null,
            'icon' => null,
        ],

        'discord' => [
            'webhook_url' => '',
            'username' => '',
            'avatar_url' => '',
        ],

        'webhook' => [
            'url' => '',
        ],
    ],

    'log_channel' => null,

    'monitor_backups' => [
        [
            'name' => 'hub',
            'disks' => $disks,
            'health_checks' => [
                MaximumAgeInDays::class => 1,
                MaximumStorageInMegabytes::class => $maxMegabytes,
            ],
        ],
        [
            'name' => 'hub-hourly',
            'disks' => $disks,
            'health_checks' => [
                MaximumAgeInDays::class => 2 / 24,
                MaximumStorageInMegabytes::class => $hourlyMaxMegabytes,
            ],
        ],
    ],

    // Every backup for 7 days and nothing older, though the newest is never deleted.
    'cleanup' => [
        'strategy' => DefaultStrategy::class,

        'default_strategy' => [
            'keep_all_backups_for_days' => 7,
            'keep_daily_backups_for_days' => 0,
            'keep_weekly_backups_for_weeks' => 0,
            'keep_monthly_backups_for_months' => 0,
            'keep_yearly_backups_for_years' => 0,
            'delete_oldest_backups_when_using_more_megabytes_than' => $maxMegabytes,
        ],

        'tries' => 1,

        'retry_delay' => 0,
    ],

];

// The hourly database backup has its own folder, so neither clear-out touches the other's backups, and its own
// temporary folder, as each run empties the folder first.
$hourly = $config;
$hourly['backup']['name'] = 'hub-hourly';
$hourly['backup']['temporary_directory'] = storage_path('app/backup-temp-hourly');
$hourly['cleanup']['default_strategy']['keep_all_backups_for_days'] = 2;
$hourly['cleanup']['default_strategy']['delete_oldest_backups_when_using_more_megabytes_than'] = $hourlyMaxMegabytes;

return $config + ['hourly' => $hourly];

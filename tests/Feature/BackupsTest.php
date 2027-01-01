<?php

use Aws\CommandInterface;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Spatie\Backup\Config\Config;
use Spatie\Backup\Tasks\Backup\DbDumperFactory;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

const BACKUP_TEST_PASSWORD = 'a-made-up-archive-password';

/**
 * Backups of a made-up storage folder onto a disk in another temporary folder, so that no test reads the real storage
 * folder or reaches R2. The database backed up is the tests' own.
 */
beforeEach(function () {
    $this->temporary = realpath(sys_get_temp_dir()).'/hub-backups-test-'.Str::random(12);
    $this->realStorage = storage_path();

    foreach ([
        'storage/oauth-private.key' => 'a made-up private key',
        'storage/oauth-public.key' => 'a made-up public key',
        'storage/app/private/files/uploads/finished.png' => 'a finished upload',
        'storage/app/private/files/incoming/unfinished.png' => 'an unfinished upload',
    ] as $path => $contents) {
        File::ensureDirectoryExists(dirname("{$this->temporary}/{$path}"));
        File::put("{$this->temporary}/{$path}", $contents);
    }

    app()->useStoragePath("{$this->temporary}/storage");

    config([
        'filesystems.disks.backups_test' => ['driver' => 'local', 'root' => "{$this->temporary}/disk", 'throw' => true],
        'logging.default' => 'null',
    ]);

    loadBackupConfig();
});

afterEach(function () {
    app()->useStoragePath($this->realStorage);
    File::deleteDirectory($this->temporary);

    // A backup command that fails leaves its own handler behind, and Ctrl-C would no longer stop the tests.
    if (extension_loaded('pcntl')) {
        pcntl_signal(SIGINT, SIG_DFL);
    }
});

/**
 * Load config/backup.php as it would be with these settings, and have the commands built again, as each keeps the config
 * it was built with. A command run with --config leaves its own config behind, so load again after one.
 *
 * @param  array<string, string>  $settings  environment variables
 * @param  array<string, mixed>  $changes  to the loaded config, by key
 */
function loadBackupConfig(array $settings = [], array $changes = []): void
{
    config(['backup' => configFileWith('backup.php', [
        'BACKUP_DISK' => 'backups_test',
        'BACKUP_ARCHIVE_PASSWORD' => BACKUP_TEST_PASSWORD,
        'BACKUP_MAIL_TO' => 'you@example.com',
        'MAIL_FROM_ADDRESS' => 'hub@example.com',
        ...$settings,
    ])]);
    config($changes);
    Config::rebind();
    app(Kernel::class)->setArtisan(null);
}

/**
 * Run a real backup, having checked that pg_dump will be given the tests' database and no other.
 *
 * @param  array<string, mixed>  $options
 */
function runTestBackup(array $options = []): int
{
    foreach (config('backup.backup.source.databases') as $connection) {
        TestCase::ensureTestDatabase(
            (string) config("database.connections.{$connection}.driver"),
            DbDumperFactory::createFromConnection($connection)->getDbName(),
        );
    }

    if (config('database.connections.pgsql.dump.dump_binary_path') === '') {
        $pgDump = (new ExecutableFinder)->find('pg_dump', null, glob('/Users/Shared/DBngin/postgresql/*/bin') ?: []);

        // Not skipped: a skip would hide that no backup was proved.
        if ($pgDump === null) {
            throw new RuntimeException("The backup tests run pg_dump, which wasn't found. Set DB_DUMP_BINARY_PATH to the folder it's in.");
        }

        config(['database.connections.pgsql.dump.dump_binary_path' => dirname($pgDump)]);
    }

    return Artisan::call('backup:run', $options);
}

function runHourlyTestBackup(): int
{
    return runTestBackup(['--only-db' => true, '--config' => 'backup.hourly']);
}

/**
 * Back up to the R2 disk, with made-up settings but for one that isn't set at all. Its requests go to the handler and
 * never out.
 */
function useBackupsR2DiskWithout(string $missing, callable $handler): void
{
    $disks = configFileWith('filesystems.php', [
        'BACKUPS_R2_ACCESS_KEY_ID' => 'test-key',
        'BACKUPS_R2_SECRET_ACCESS_KEY' => 'test-secret',
        'BACKUPS_R2_BUCKET' => 'example-hub-backups',
        'R2_ENDPOINT' => 'https://example.r2.cloudflarestorage.com',
        $missing => null,
    ])['disks'];

    config(['filesystems.disks.backups_r2' => [...$disks['backups_r2'], 'handler' => $handler]]);
    Storage::forgetDisk('backups_r2');
    loadBackupConfig(['BACKUP_DISK' => 'backups_r2']);
}

/**
 * With no key and secret the AWS SDK looks for others: in the environment, in the home folder's files and over the
 * network. Keep it from all three, so that no test reads or sends a real one.
 */
function withoutOtherAwsCredentials(string $home, Closure $run): void
{
    $settings = [
        'HOME' => $home,
        'AWS_EC2_METADATA_DISABLED' => 'true',
        'AWS_ACCESS_KEY_ID' => null,
        'AWS_SECRET_ACCESS_KEY' => null,
        'AWS_PROFILE' => null,
        'AWS_SHARED_CREDENTIALS_FILE' => null,
        'AWS_CONFIG_FILE' => null,
        'AWS_ROLE_ARN' => null,
        'AWS_WEB_IDENTITY_TOKEN_FILE' => null,
        'AWS_CONTAINER_CREDENTIALS_RELATIVE_URI' => null,
        'AWS_CONTAINER_CREDENTIALS_FULL_URI' => null,
    ];
    $previous = [];

    foreach ($settings as $name => $value) {
        $previous[$name] = getenv($name);
        putenv($value === null ? $name : "{$name}={$value}");
    }

    try {
        $run();
    } finally {
        foreach ($previous as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }
}

/**
 * The files of the backups disk, as paths from its root.
 *
 * @return list<string>
 */
function backupsOnDisk(string $folder = ''): array
{
    $files = Storage::disk('backups_test')->allFiles($folder);
    sort($files);

    return $files;
}

/**
 * The one backup in a folder, opened with the password.
 */
function openBackup(string $folder): ZipArchive
{
    $backups = backupsOnDisk($folder);

    expect($backups)->toHaveCount(1, Artisan::output());

    $zip = new ZipArchive;
    $zip->open(Storage::disk('backups_test')->path($backups[0]), ZipArchive::RDONLY);
    $zip->setPassword(BACKUP_TEST_PASSWORD);

    return $zip;
}

/**
 * Where a backup's zip has the dump of the database.
 */
function dumpInZip(): string
{
    return 'db-dumps/postgresql-'.DB::connection()->getDatabaseName().'.sql';
}

/**
 * @return list<string> the names of everything in a zip, folders included
 */
function namesInZip(ZipArchive $zip): array
{
    $names = array_map(fn (int $index): string => $zip->getNameIndex($index), range(0, $zip->numFiles - 1));
    sort($names);

    return $names;
}

/**
 * @return list<string>
 */
function filesInZip(ZipArchive $zip): array
{
    return array_values(array_filter(namesInZip($zip), fn (string $name): bool => ! str_ends_with($name, '/')));
}

/**
 * What the temporary folders still hold.
 *
 * @return list<string>
 */
function leftInBackupTemp(): array
{
    return [
        ...File::glob(storage_path('app/backup-temp/*')),
        ...File::glob(storage_path('app/backup-temp-hourly/*')),
    ];
}

/**
 * @return list<array{to: string, from: string, text: string}>
 */
function sentBackupMail(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()->map(fn (SentMessage $message): array => [
        'to' => $message->getOriginalMessage()->getTo()[0]->getAddress(),
        'from' => $message->getOriginalMessage()->getFrom()[0]->getAddress(),
        'text' => $message->getOriginalMessage()->getTextBody(),
    ])->values()->all();
}

/**
 * A stand-in for a backup made this many minutes ago. A large one takes no room, as nothing is written in it.
 */
function putOldBackup(string $folder, int $minutesAgo, int $megabytes = 0): string
{
    $path = $folder.'/'.now()->subMinutes($minutesAgo)->format('Y-m-d-H-i-s').'.zip';
    Storage::disk('backups_test')->put($path, 'x');

    if ($megabytes > 0) {
        $handle = fopen(Storage::disk('backups_test')->path($path), 'r+');
        ftruncate($handle, $megabytes * 1024 * 1024);
        fclose($handle);
    }

    return $path;
}

/**
 * The backup tasks routes/console.php schedules with the config as it is.
 *
 * @return list<array{string, string, string|null, int|null}> command, times, name and minutes an overlap is held off
 */
function scheduledBackupTasks(): array
{
    app()->instance(Schedule::class, $schedule = new Schedule);
    ScheduleFacade::clearResolvedInstance(Schedule::class);

    require base_path('routes/console.php');

    return collect($schedule->events())
        ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'backup:'))
        ->map(fn (Event $event): array => [
            'backup:'.Str::after($event->command, 'backup:'),
            $event->expression,
            $event->description,
            $event->withoutOverlapping ? $event->expiresAt : null,
        ])
        ->values()
        ->all();
}

test('the nightly backup holds the database, the Passport keys and the finished files, encrypted with AES-256', function () {
    expect(runTestBackup())->toBe(0, Artisan::output());

    $zip = openBackup('hub');
    $files = ['app/private/files/uploads/finished.png', dumpInZip(), 'oauth-private.key', 'oauth-public.key'];
    sort($files);

    expect(filesInZip($zip))->toBe($files)
        ->and(implode("\n", namesInZip($zip)))->not->toContain('incoming')
        ->and($zip->getFromName('app/private/files/uploads/finished.png'))->toBe('a finished upload')
        ->and($zip->getFromName('oauth-private.key'))->toBe('a made-up private key');

    foreach ($files as $file) {
        expect($zip->statName($file)['encryption_method'])->toBe(ZipArchive::EM_AES_256);
    }

    $zip->setPassword('not-the-password');

    expect($zip->getFromName('oauth-private.key'))->toBeFalse()
        ->and(leftInBackupTemp())->toBe([])
        ->and(sentBackupMail())->toBe([]);
});

// As on a server whose releases share one storage folder, which each reaches through a link.
test('a nightly backup through a linked storage folder has the same names, and no path of the server', function () {
    rename("{$this->temporary}/storage", "{$this->temporary}/shared");
    symlink("{$this->temporary}/shared", "{$this->temporary}/storage");
    loadBackupConfig();

    expect(runTestBackup())->toBe(0, Artisan::output());

    $files = ['app/private/files/uploads/finished.png', dumpInZip(), 'oauth-private.key', 'oauth-public.key'];
    sort($files);

    expect(filesInZip(openBackup('hub')))->toBe($files);
});

test('the hourly backup goes in its own folder and holds only the database', function () {
    expect(runHourlyTestBackup())->toBe(0, Artisan::output())
        ->and(backupsOnDisk('hub'))->toBe([]);

    $zip = openBackup('hub-hourly');

    expect(filesInZip($zip))->toBe([dumpInZip()])
        ->and($zip->statName(dumpInZip())['encryption_method'])->toBe(ZipArchive::EM_AES_256)
        ->and(leftInBackupTemp())->toBe([]);
});

// This reads the dump. It doesn't show that one restores: docs/backups.md has that test, by hand.
test('the dump creates every table, carries the migrations as data, and gives nothing an owner or a grant', function () {
    expect(runHourlyTestBackup())->toBe(0, Artisan::output());

    $dump = openBackup('hub-hourly')->getFromName(dumpInZip());
    $tables = array_column(Schema::getTables('public'), 'name');
    $migrations = DB::table('migrations')->get();

    expect($tables)->toContain('issues')
        ->and($migrations)->not->toBeEmpty();

    foreach ($tables as $table) {
        expect($dump)->toMatch('/^CREATE TABLE public\."?'.preg_quote($table, '/').'"? \(/m');
    }

    expect($dump)->toContain('COPY public.migrations ');

    foreach ($migrations as $migration) {
        expect($dump)->toContain("\n{$migration->id}\t{$migration->migration}\t{$migration->batch}\n");
    }

    expect($dump)->not->toContain('OWNER TO')
        ->and($dump)->not->toMatch('/^(GRANT|REVOKE) /m');
});

test('no backup is made that would not be encrypted, and the reason is emailed', function (array $settings, array $changes) {
    loadBackupConfig($settings, $changes);

    expect(runTestBackup())->toBe(1)
        ->and(leftInBackupTemp())->toBe([]);

    expect(runHourlyTestBackup())->toBe(1)
        ->and(leftInBackupTemp())->toBe([])
        ->and(backupsOnDisk())->toBe([]);

    $mail = sentBackupMail();

    expect($mail)->toHaveCount(2);

    foreach ($mail as $message) {
        expect($message['to'])->toBe('you@example.com')
            ->and($message['text'])->toContain('Set BACKUP_ARCHIVE_PASSWORD');
    }
})->with([
    'no password' => [['BACKUP_ARCHIVE_PASSWORD' => ''], []],
    'encryption turned off' => [[], ['backup.backup.encryption' => 'none', 'backup.hourly.backup.encryption' => 'none']],
]);

test('a bucket setting that is not there at all fails the check, the clear-out and the backup, and each is emailed', function (string $missing, ?string $asks) {
    $hosts = [];
    useBackupsR2DiskWithout($missing, function (CommandInterface $command, RequestInterface $request) use (&$hosts) {
        $hosts[] = $request->getUri()->getHost();

        throw new RuntimeException('The request was refused.');
    });

    withoutOtherAwsCredentials("{$this->temporary}/home", function () {
        expect(Artisan::call('backup:monitor'))->toBe(1)
            ->and(Artisan::call('backup:clean'))->toBe(1)
            ->and(runHourlyTestBackup())->toBe(1)
            ->and(leftInBackupTemp())->toBe([]);
    });

    // One for each set from the check, then one from the clear-out and one from the backup.
    expect(array_column(sentBackupMail(), 'to'))->toBe(array_fill(0, 4, 'you@example.com'))
        ->and(array_values(array_unique($hosts)))->toBe($asks === null ? [] : [$asks]);
})->with([
    'the bucket' => ['BACKUPS_R2_BUCKET', null],
    'the key' => ['BACKUPS_R2_ACCESS_KEY_ID', null],
    'the secret' => ['BACKUPS_R2_SECRET_ACCESS_KEY', null],
    // With no endpoint the SDK asks Amazon instead.
    'the endpoint' => ['R2_ENDPOINT', 's3.auto.amazonaws.com'],
]);

test('each set has a temporary folder of its own, as each run empties its folder first', function () {
    expect(config('backup.hourly.backup.temporary_directory'))->not->toBe(config('backup.backup.temporary_directory'));
});

test('with a backup disk, the backups, clear-outs and check are scheduled', function () {
    expect(config('app.timezone'))->toBe('UTC')
        ->and(scheduledBackupTasks())->toBe([
            ['backup:clean', '0 15 * * *', 'clear-old-backups', null],
            ['backup:clean --config=backup.hourly', '5 15 * * *', 'clear-old-database-backups', null],
            ['backup:run', '30 15 * * *', 'back-up-hub', 120],
            ['backup:run --only-db --config=backup.hourly', '40 * * * *', 'back-up-database', 60],
            ['backup:monitor', '0 23 * * *', 'check-backups', null],
        ]);
});

test('with no backup disk, nothing to do with backups is scheduled', function () {
    loadBackupConfig(['BACKUP_DISK' => '']);

    expect(scheduledBackupTasks())->toBe([]);
});

test('nightly backups are kept 7 days and hourly ones 2, and neither clear-out touches the other', function () {
    $this->travelTo('2027-03-20 15:00:00');
    $day = 24 * 60;

    $nightly = array_map(fn (int $days): string => putOldBackup('hub', $days * $day), [1, 6, 8, 30]);
    $hourly = array_map(fn (int $hours): string => putOldBackup('hub-hourly', $hours * 60), [1, 47, 49, 200]);

    expect(Artisan::call('backup:clean'))->toBe(0)
        ->and(backupsOnDisk('hub'))->toEqualCanonicalizing([$nightly[0], $nightly[1]])
        ->and(backupsOnDisk('hub-hourly'))->toEqualCanonicalizing($hourly);

    expect(Artisan::call('backup:clean', ['--config' => 'backup.hourly']))->toBe(0)
        ->and(backupsOnDisk('hub-hourly'))->toEqualCanonicalizing([$hourly[0], $hourly[1]])
        ->and(backupsOnDisk('hub'))->toEqualCanonicalizing([$nightly[0], $nightly[1]]);
});

test('a clear-out never deletes the newest backup, however old', function (array $options, string $folder) {
    $newest = putOldBackup($folder, 30 * 24 * 60);
    putOldBackup($folder, 40 * 24 * 60);

    expect(Artisan::call('backup:clean', $options))->toBe(0)
        ->and(backupsOnDisk($folder))->toBe([$newest]);
})->with([
    'nightly' => [[], 'hub'],
    'hourly' => [['--config' => 'backup.hourly'], 'hub-hourly'],
]);

test('a clear-out deletes the oldest backups past the size limit, kept days or not', function (array $options, string $folder, int $megabytes) {
    $newest = putOldBackup($folder, 60, $megabytes);
    putOldBackup($folder, 120, $megabytes);

    expect(Artisan::call('backup:clean', $options))->toBe(0)
        ->and(backupsOnDisk($folder))->toBe([$newest]);
})->with([
    'nightly, past 2000 MB' => [[], 'hub', 1001],
    'hourly, past 1000 MB' => [['--config' => 'backup.hourly'], 'hub-hourly', 501],
]);

test('the check emails about a set that is missing, too old or too big, without the queue', function (?array $nightly, ?array $hourly, array $unhealthy) {
    config(['queue.default' => 'database']);
    $this->travelTo('2027-03-20 23:00:00');

    foreach (['hub' => $nightly, 'hub-hourly' => $hourly] as $folder => $backup) {
        if ($backup !== null) {
            putOldBackup($folder, ...$backup);
        }
    }

    expect(Artisan::call('backup:monitor'))->toBe($unhealthy === [] ? 0 : 1, Artisan::output());

    $mail = sentBackupMail();

    expect($mail)->toHaveCount(count($unhealthy))
        ->and(DB::table('jobs')->count())->toBe(0);

    foreach ($unhealthy as $index => $folder) {
        expect($mail[$index]['to'])->toBe('you@example.com')
            ->and($mail[$index]['text'])->toContain("Backup name: {$folder}\n");
    }
})->with([
    'both healthy, each just young enough' => [[24 * 60 - 1], [119], []],
    'the nightly one just too old' => [[24 * 60 + 1], [1], ['hub']],
    'the hourly one just too old' => [[1], [121], ['hub-hourly']],
    'no nightly one' => [null, [1], ['hub']],
    'no hourly one' => [[1], null, ['hub-hourly']],
    'none at all' => [null, null, ['hub', 'hub-hourly']],
    'the nightly ones too big' => [[1, 2001], [1], ['hub']],
    'the hourly ones too big' => [[1], [1, 1001], ['hub-hourly']],
]);

test('with no address to email, or not one address, commands still run and nothing is sent', function (string $address) {
    loadBackupConfig(['BACKUP_MAIL_TO' => $address, 'BACKUP_ARCHIVE_PASSWORD' => '']);

    expect(Artisan::call('list'))->toBe(0)
        ->and(Artisan::call('backup:monitor'))->toBe(1)
        ->and(runTestBackup())->toBe(1)
        ->and(sentBackupMail())->toBe([]);
})->with([
    'empty' => [''],
    'not an address' => ['you.example.com'],
    'two addresses' => ['you@example.com, them@example.com'],
]);

test('a sender address that is not one stops no command', function () {
    loadBackupConfig(['MAIL_FROM_ADDRESS' => 'hub.example.com']);

    expect(Artisan::call('list'))->toBe(0)
        ->and(Artisan::call('backup:monitor'))->toBe(1)
        ->and(array_column(sentBackupMail(), 'from'))->toBe(['hello@example.com', 'hello@example.com']);
});

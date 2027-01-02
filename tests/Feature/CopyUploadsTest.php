<?php

use App\Models\Upload;
use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToReadFile;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/** Files "in R2" and the backups disk are both faked, so that no test reaches R2. */
beforeEach(function () {
    $this->travelTo('2027-03-20 16:25:00');
    config(['filesystems.files.disk' => 'files_r2', 'logging.default' => 'null']);
    Storage::fake('files_r2');
    Storage::fake('backups_test');
    loadBackupConfig();
});

/**
 * A finished upload of these contents, with its file on the files disk.
 *
 * @param  array<string, mixed>  $attributes
 */
function uploadWithFile(string $contents = 'some bytes', array $attributes = []): Upload
{
    $upload = uploadRecord($contents, $attributes);
    Storage::disk('files_r2')->put($upload->path, $contents);

    return $upload;
}

/**
 * The same, with no file.
 *
 * @param  array<string, mixed>  $attributes
 */
function uploadRecord(string $contents = 'some bytes', array $attributes = []): Upload
{
    return Upload::factory()->create([
        'size' => strlen($contents),
        'sha256' => hash('sha256', $contents),
        'finished_at' => now()->subHour(),
        ...$attributes,
    ]);
}

function copyOf(Upload $upload): string
{
    return "hub-files/{$upload->path}";
}

/**
 * Keep the backups on the R2 disk, with made-up settings. Its requests go to the handler and never out.
 */
function useBackupsR2Disk(callable $handler, string $bucket = 'example-hub-backups'): void
{
    config([
        'filesystems.disks.backups_r2.key' => 'test-key',
        'filesystems.disks.backups_r2.secret' => 'test-secret',
        'filesystems.disks.backups_r2.bucket' => $bucket,
        'filesystems.disks.backups_r2.endpoint' => 'https://example.r2.cloudflarestorage.com',
        'filesystems.disks.backups_r2.handler' => $handler,
    ]);
    Storage::forgetDisk('backups_r2');
    loadBackupConfig(['BACKUP_DISK' => 'backups_r2']);
}

function accessDeniedByR2(CommandInterface $command): mixed
{
    return Create::rejectionFor(new S3Exception('Access Denied', $command, [
        'code' => 'AccessDenied',
        'response' => new Response(403),
    ]));
}

test('finished uploads are copied byte for byte, and nothing else is', function () {
    $image = uploadWithFile("\x89PNG\r\n\x00\xff");
    $text = uploadWithFile('a note');
    $unfinished = uploadWithFile('half sent', ['finished_at' => null]);
    Storage::disk('files_r2')->put('uploads/no-record.png', 'nobody knows');

    expect(Artisan::call('upload:back-up'))->toBe(0)
        ->and(Artisan::output())->toContain('Copied: 2. Already there: 0. Problems: 0.')
        ->and(Storage::disk('backups_test')->allFiles())->toEqualCanonicalizing([copyOf($image), copyOf($text)])
        ->and(Storage::disk('backups_test')->get(copyOf($image)))->toBe("\x89PNG\r\n\x00\xff")
        ->and(Storage::disk('backups_test')->get(copyOf($text)))->toBe('a note')
        ->and($unfinished->fresh()->finished_at)->toBeNull()
        ->and(sentBackupMail())->toBe([]);
});

test('a second run copies only what is new, and a copy whose original has gone stays', function () {
    $first = uploadWithFile('the first');
    Artisan::call('upload:back-up');

    expect(Artisan::call('upload:back-up'))->toBe(0)
        ->and(Artisan::output())->toContain('Copied: 0. Already there: 1.');

    Storage::disk('files_r2')->delete($first->path);
    $second = uploadWithFile('the second');

    expect(Artisan::call('upload:back-up'))->toBe(0)
        ->and(Artisan::output())->toContain('Copied: 1. Already there: 1.')
        ->and(Storage::disk('backups_test')->allFiles())->toEqualCanonicalizing([copyOf($first), copyOf($second)])
        ->and(Storage::disk('backups_test')->get(copyOf($first)))->toBe('the first');
});

test('a copy with the wrong size is left exactly as it was, and is emailed', function () {
    $upload = uploadWithFile('the whole file');
    Storage::disk('backups_test')->put(copyOf($upload), 'the wh');

    expect(Artisan::call('upload:back-up'))->toBe(1)
        ->and(Storage::disk('backups_test')->get(copyOf($upload)))->toBe('the wh')
        ->and(sentBackupMail())->toHaveCount(1)
        ->and(sentBackupMail()[0]['text'])->toContain("{$upload->path}: the file in the backups bucket is 6 bytes, not 14");
});

test('a missing file and one that does not match are named in one email, and the others are still copied', function () {
    $missing = uploadRecord();
    $damaged = uploadWithFile('as it was');
    Storage::disk('files_r2')->put($damaged->path, 'as it isn');
    $fine = uploadWithFile('fine');

    expect(Artisan::call('upload:back-up'))->toBe(1)
        ->and(Storage::disk('backups_test')->allFiles())->toBe([copyOf($fine)]);

    $mail = sentBackupMail();

    expect($mail)->toHaveCount(1)
        ->and($mail[0]['text'])->toContain(
            'Copying uploaded files to the backups bucket failed',
            'Copied: 1. Already there: 0. Problems: 2.',
            "{$missing->path}: missing from the files bucket",
            "{$damaged->path}: the file in the files bucket",
            'SHA-256',
        )
        ->not->toContain('Stopped early')
        ->and($mail[0]['text'])->not->toContain('Number of backups');
});

test('the email names the first 20 problems and counts the rest', function () {
    $uploads = collect(range(1, 23))->map(fn () => uploadRecord());

    expect(Artisan::call('upload:back-up'))->toBe(1);

    $text = sentBackupMail()[0]['text'];

    expect($text)->toContain($uploads[19]->path, 'and 3 more')
        ->not->toContain($uploads[20]->path);
});

test('the email goes to BACKUP_MAIL_TO from the backup sender, without the queue', function () {
    config(['queue.default' => 'database']);
    uploadRecord();

    expect(Artisan::call('upload:back-up'))->toBe(1)
        ->and(sentBackupMail())->toHaveCount(1)
        ->and(sentBackupMail()[0]['to'])->toBe('you@example.com')
        ->and(sentBackupMail()[0]['from'])->toBe('hub@example.com')
        ->and(DB::table('jobs')->count())->toBe(0);
});

test('with no address to email, or not one address, the copy still finishes and nothing is sent', function (string $address) {
    loadBackupConfig(['BACKUP_MAIL_TO' => $address]);
    uploadRecord();
    $fine = uploadWithFile('fine');

    expect(Artisan::call('upload:back-up'))->toBe(1)
        ->and(Storage::disk('backups_test')->allFiles())->toBe([copyOf($fine)])
        ->and(sentBackupMail())->toBe([]);
})->with([
    'empty' => [''],
    'not an address' => ['you.example.com'],
]);

test('an email that cannot be sent is reported, and the command still fails', function () {
    Exceptions::fake();
    Mail::extend('broken', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('The mail server is down.');
        }

        public function __toString(): string
        {
            return 'broken';
        }
    });
    config(['mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'broken']]);
    uploadRecord();

    expect(Artisan::call('upload:back-up'))->toBe(1);

    Exceptions::assertReported(fn (RuntimeException $exception): bool => str_starts_with($exception->getMessage(), 'Copying uploaded files to the backups bucket failed'));
    Exceptions::assertReported(fn (TransportException $exception): bool => $exception->getMessage() === 'The mail server is down.');
});

test('problems name files by their paths, not by the names they were given', function () {
    $upload = uploadRecord(attributes: ['name' => 'Salary review.pdf']);

    expect(Artisan::call('upload:back-up'))->toBe(1)
        ->and(Artisan::output())->toContain($upload->path)->not->toContain('Salary')
        ->and(sentBackupMail()[0]['text'])->toContain($upload->path)->not->toContain('Salary');
});

test('a files bucket setting that is not there is emailed, not a crash', function () {
    Exceptions::fake();
    useR2Disk();
    config(['filesystems.disks.files_r2.bucket' => null]);
    Storage::forgetDisk('files_r2');
    uploadRecord();

    expect(Artisan::call('upload:back-up'))->toBe(1)
        ->and(sentBackupMail())->toHaveCount(1)
        ->and(sentBackupMail()[0]['text'])->toContain('failed: before it finished', 'bucket')
        ->not->toContain('test-secret')
        ->not->toContain('test-key');

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getPrevious() instanceof TypeError);
});

test('a listing that fails stops the run at once, and is emailed', function (string $bucket) {
    $asked = [];
    useBackupsR2Disk(function (CommandInterface $command) use (&$asked) {
        $asked[] = $command->getName();

        return accessDeniedByR2($command);
    }, $bucket);
    uploadWithFile();

    expect(Artisan::call('upload:back-up'))->toBe(1)
        ->and($asked)->toBe($bucket === '' ? [] : ['ListObjectsV2'])
        ->and(sentBackupMail())->toHaveCount(1)
        ->and(sentBackupMail()[0]['text'])->toContain('failed: before it finished')
        ->not->toContain('test-secret');
})->with([
    'refused' => ['example-hub-backups'],
    'no bucket named' => [''],
]);

test('ten storage errors in a row stop the run', function () {
    Exceptions::fake();
    $puts = 0;
    useBackupsR2Disk(function (CommandInterface $command) use (&$puts) {
        if ($command->getName() === 'ListObjectsV2') {
            return Create::promiseFor(new Result);
        }

        $puts++;

        return accessDeniedByR2($command);
    });
    $uploads = collect(range(1, 12))->map(fn () => uploadWithFile());

    expect(Artisan::call('upload:back-up'))->toBe(1)
        ->and($puts)->toBe(10)
        ->and(Artisan::output())->toContain('Stopped early')
        ->and(sentBackupMail())->toHaveCount(1)
        ->and(sentBackupMail()[0]['text'])->toContain(
            'Stopped early after 10 storage errors in a row',
            "{$uploads[0]->path}: couldn't be copied (AccessDenied)",
        )
        ->not->toContain($uploads[10]->path);
});

test('a copy that works starts the count of errors again', function () {
    Exceptions::fake();
    $puts = 0;
    useBackupsR2Disk(function (CommandInterface $command) use (&$puts) {
        if ($command->getName() === 'ListObjectsV2') {
            return Create::promiseFor(new Result);
        }

        return ++$puts === 10 ? Create::promiseFor(new Result) : accessDeniedByR2($command);
    });
    collect(range(1, 19))->each(fn () => uploadWithFile());

    expect(Artisan::call('upload:back-up'))->toBe(1)
        ->and($puts)->toBe(19)
        ->and(Artisan::output())->not->toContain('Stopped early');
});

test('missing files do not count towards stopping', function () {
    collect(range(1, 12))->each(fn () => uploadRecord());
    $fine = uploadWithFile('fine');

    expect(Artisan::call('upload:back-up'))->toBe(1)
        ->and(Artisan::output())->toContain('Copied: 1. Already there: 0. Problems: 12.')->not->toContain('Stopped early')
        ->and(Storage::disk('backups_test')->allFiles())->toBe([copyOf($fine)]);
});

test('on R2 a 17 MB file is one PutObject, and nothing is deleted or copied over', function () {
    $contents = str_repeat('a', 17 * 1024 * 1024);
    // A type the path wouldn't give, so that the one sent can only be the record's.
    $upload = uploadRecord($contents, ['mime_type' => 'application/x-as-recorded']);
    $asked = [];
    $sent = null;

    useR2Disk(function (CommandInterface $command) use (&$asked, $contents) {
        $asked[] = $command->getName();

        return Create::promiseFor(new Result(['Body' => Utils::streamFor($contents)]));
    });
    useBackupsR2Disk(function (CommandInterface $command, RequestInterface $request) use (&$asked, &$sent) {
        $asked[] = $command->getName();

        if ($command->getName() === 'PutObject') {
            $sent = [
                $command['Key'],
                $request->getBody()->getSize(),
                $request->getHeaderLine('Content-Type'),
                $request->getHeaderLine('x-amz-acl'),
            ];
        }

        return Create::promiseFor(new Result);
    });

    expect(Artisan::call('upload:back-up'))->toBe(0, Artisan::output())
        ->and($asked)->toBe(['ListObjectsV2', 'GetObject', 'PutObject'])
        ->and($sent)->toBe([copyOf($upload), strlen($contents), 'application/x-as-recorded', 'private']);
});

/**
 * Have an R2 disk already set up answer every request with a 404, as HTTP, so that the SDK reads the error itself. As
 * from R2, the answer to a HEAD has no body to name the error.
 *
 * @param  list<string>  $asked  filled with the method of each request
 */
function answerNotFound(string $disk, string $code, array &$asked): void
{
    config(["filesystems.disks.{$disk}" => [
        ...Arr::except(config()->array("filesystems.disks.{$disk}"), 'handler'),
        'http_handler' => function (RequestInterface $request) use ($code, &$asked) {
            $asked[] = $request->getMethod();
            $body = $request->getMethod() === 'HEAD' ? '' : "<Error><Code>{$code}</Code><Message>Made up.</Message></Error>";

            return Create::rejectionFor([
                'exception' => new RuntimeException('Not Found'),
                // Not seekable, as a download that's streamed isn't.
                'response' => new Response(404, ['Content-Type' => 'application/xml'], new NoSeekStream(Utils::streamFor($body))),
                'connection_error' => false,
            ]);
        },
    ]]);
    Storage::forgetDisk($disk);
}

dataset('directions', [
    'copying' => ['upload:back-up', 'files_r2', 'files bucket'],
    'restoring' => ['upload:restore', 'backups_r2', 'backups bucket'],
]);

test('on R2 a file that is not there is reported as missing', function (string $command, string $source, string $bucket) {
    Exceptions::fake();
    $source === 'files_r2' ? useR2Disk() : useBackupsR2Disk(fn () => null);
    $asked = [];
    answerNotFound($source, 'NoSuchKey', $asked);
    $uploads = collect(range(1, 12))->map(fn () => uploadRecord());

    expect(Artisan::call($command))->toBe(1)
        ->and(Artisan::output())
        ->toContain("{$uploads[11]->path}: missing from the {$bucket}")
        ->not->toContain('Stopped early')
        ->and(array_slice($asked, 0, 2))->toBe(['GET', 'HEAD']);
})->with('directions');

test('on R2 a bucket that is not there is a storage error, not a missing file', function (string $command, string $source) {
    Exceptions::fake();
    $source === 'files_r2' ? useR2Disk() : useBackupsR2Disk(fn () => null);
    $asked = [];
    answerNotFound($source, 'NoSuchBucket', $asked);
    $uploads = collect(range(1, 12))->map(fn () => uploadRecord());

    expect(Artisan::call($command))->toBe(1)
        ->and(Artisan::output())
        ->toContain("{$uploads[0]->path}: couldn't be copied (NoSuchBucket)", 'Stopped early')
        ->not->toContain('missing from')
        ->and($asked)->toBe(array_fill(0, 10, 'GET'));

    Exceptions::assertReported(fn (UnableToReadFile $exception): bool => str_contains($exception->getMessage(), 'NoSuchBucket'));
})->with('directions');

test('on R2 a restore only lists, reads and puts', function () {
    $upload = uploadRecord('come back');
    $asked = [];

    useR2Disk(function (CommandInterface $command) use (&$asked) {
        $asked[] = ['files', $command->getName(), $command['Key'] ?? $command['Prefix']];

        return Create::promiseFor(new Result);
    });
    useBackupsR2Disk(function (CommandInterface $command) use (&$asked) {
        $asked[] = ['backups', $command->getName(), $command['Key']];

        return Create::promiseFor(new Result(['Body' => Utils::streamFor('come back')]));
    });

    expect(Artisan::call('upload:restore'))->toBe(0, Artisan::output())
        ->and($asked)->toBe([
            ['files', 'ListObjectsV2', 'uploads/'],
            ['backups', 'GetObject', copyOf($upload)],
            ['files', 'PutObject', $upload->path],
        ]);
});

test('a restore puts back only what is missing, and refuses a damaged copy', function () {
    $lost = uploadWithFile('lost');
    $kept = uploadWithFile('kept');
    $damaged = uploadWithFile('whole');
    Artisan::call('upload:back-up');
    $cutShort = uploadWithFile('a longer file');
    $never = uploadRecord();

    Storage::disk('files_r2')->delete([$lost->path, $damaged->path]);
    Storage::disk('files_r2')->put($cutShort->path, 'a long');
    Storage::disk('backups_test')->put(copyOf($damaged), 'wholf');
    Storage::disk('backups_test')->put(copyOf($kept), 'kepT');

    expect(Artisan::call('upload:restore'))->toBe(1)
        ->and(Artisan::output())->toContain(
            'Copied: 1. Already there: 1. Problems: 3.',
            "{$damaged->path}: the file in the backups bucket doesn't match its SHA-256",
            "{$cutShort->path}: the file in the files bucket is 6 bytes, not 13",
            "{$never->path}: missing from the backups bucket",
        )
        ->and(Storage::disk('files_r2')->get($lost->path))->toBe('lost')
        ->and(Storage::disk('files_r2')->get($kept->path))->toBe('kept')
        ->and(Storage::disk('files_r2')->get($cutShort->path))->toBe('a long')
        ->and(Storage::disk('files_r2')->exists($damaged->path))->toBeFalse()
        ->and(sentBackupMail())->toBe([]);
});

test('with nothing to copy to or from, the copy says why and a restore fails', function (array $settings, array $changes, string $why) {
    loadBackupConfig($settings, $changes);
    uploadWithFile();

    expect(Artisan::call('upload:back-up'))->toBe(0)
        ->and(Artisan::output())->toContain($why)
        ->and(Artisan::call('upload:restore'))->toBe(1)
        ->and(Artisan::output())->toContain($why)
        ->and(Storage::disk('backups_test')->allFiles())->toBe([])
        ->and(sentBackupMail())->toBe([]);
})->with([
    'no backup disk' => [['BACKUP_DISK' => ''], [], 'BACKUP_DISK is empty.'],
    'files on the server' => [[], ['filesystems.files.disk' => 'files'], "FILES_DISK isn't files_r2."],
]);

test('the copy is scheduled for 16:25 UTC only with a backup disk and files in R2', function (array $settings, array $changes, array $tasks) {
    loadBackupConfig($settings, $changes);

    $scheduled = collect(reloadSchedule()->events())
        ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'upload:'))
        ->map(fn (Event $event): array => [$event->expression, $event->description, $event->withoutOverlapping])
        ->values()
        ->all();

    expect($scheduled)->toBe($tasks);
})->with([
    'both' => [[], [], [['25 16 * * *', 'back-up-uploads', false]]],
    'no backup disk' => [['BACKUP_DISK' => ''], [], []],
    'files on the server' => [[], ['filesystems.files.disk' => 'files'], []],
]);

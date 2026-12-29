<?php

use App\Actions\Uploads\ClearAbandonedUploads;
use App\Actions\Uploads\FinishUpload;
use App\Actions\Uploads\StartUpload;
use App\Models\Upload;
use App\Models\User;
use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToDeleteFile;

beforeEach(function () {
    $this->travelTo('2026-12-29 09:00:00');
    Storage::fake('files');
    $this->person = User::factory()->create();
});

/**
 * An unfinished upload whose URL expired a day ago, unless told otherwise, with no file.
 *
 * @param  array<string, mixed>  $attributes
 */
function leftUnfinished(array $attributes = []): Upload
{
    return Upload::factory()->unfinished()->create(['expires_at' => now()->subDay(), ...$attributes]);
}

/**
 * Put a file on the disk, last written two days ago unless told otherwise.
 */
function fileWritten(string $path, ?DateTimeInterface $at = null): string
{
    Upload::disk()->put($path, 'some bytes');
    touch(Upload::disk()->path($path), ($at ?? now()->subDays(2))->getTimestamp());

    return $path;
}

function clearAbandoned(): void
{
    app(ClearAbandonedUploads::class)->handle();
}

/**
 * Run something just after the list of abandoned uploads is read, before any of them is looked at again.
 */
function afterTheAbandonedAreListed(Closure $meanwhile): void
{
    $done = false;
    DB::listen(function (QueryExecuted $query) use (&$done, $meanwhile): void {
        if (! $done && str_starts_with($query->sql, 'select "id" from "uploads"')) {
            $done = true;
            $meanwhile();
        }
    });
}

test('an upload still unfinished a day after its URL expired is deleted, with its files', function () {
    $sent = leftUnfinished();
    fileWritten($sent->putPath(), now());
    fileWritten($sent->path, now());
    $nothingSent = leftUnfinished();

    clearAbandoned();

    expect(Upload::query()->count())->toBe(0)
        ->and(Upload::disk()->allFiles())->toBe([])
        ->and($nothingSent->fresh())->toBeNull();
});

test('a newer unfinished upload and an old finished one are kept, with their files', function () {
    $recent = leftUnfinished(['expires_at' => now()->subDay()->addSecond()]);
    $finished = Upload::factory()->create(['expires_at' => now()->subYear(), 'finished_at' => now()->subYear()]);
    $files = [fileWritten($recent->putPath()), fileWritten($finished->path)];

    clearAbandoned();

    expect(Upload::query()->pluck('id')->all())->toEqualCanonicalizing([$recent->id, $finished->id])
        ->and(Upload::disk()->allFiles())->toEqualCanonicalizing($files);
});

test('an upload finished while the clearing runs is kept, with its file', function () {
    $upload = leftUnfinished(['size' => 10, 'sha256' => hash('sha256', 'some bytes')]);
    fileWritten($upload->putPath());
    afterTheAbandonedAreListed(fn () => app(FinishUpload::class)->handle($upload->actor, $upload->id));

    clearAbandoned();

    expect($upload->fresh())->not->toBeNull()
        ->and($upload->fresh()->finished_at)->not->toBeNull()
        ->and(Upload::disk()->allFiles())->toBe([$upload->path])
        ->and(Upload::disk()->get($upload->path))->toBe('some bytes');
});

test('an upload started again while the clearing runs is kept, with its file', function () {
    $upload = leftUnfinished(['name' => 'shot.png', 'size' => 10, 'sha256' => hash('sha256', 'some bytes')]);
    $file = fileWritten($upload->putPath());
    afterTheAbandonedAreListed(fn () => app(StartUpload::class)->handle($upload->actor, 'shot.png', 10, $upload->sha256));

    clearAbandoned();

    expect($upload->fresh())->not->toBeNull()
        ->and($upload->fresh()->expires_at->toDateTimeString())->toBe('2026-12-29 09:15:00')
        ->and(Upload::disk()->allFiles())->toBe([$file]);
});

test('each upload is locked while it is deleted, so that a finish or a start waits', function () {
    leftUnfinished();
    leftUnfinished();
    $locks = [];
    $levels = [];
    DB::listen(function (QueryExecuted $query) use (&$locks, &$levels): void {
        if (preg_match('/from "uploads".* for update$/', $query->sql) === 1) {
            $locks[] = $query->sql;
            $levels[] = DB::transactionLevel();
        }
    });
    // The tests run in a transaction of their own, and a lock taken only in that one would be let go at once.
    $outside = DB::transactionLevel();

    clearAbandoned();

    expect($levels)->toBe([$outside + 1, $outside + 1])
        ->and($locks[0])->toContain('"finished_at" is null', '"expires_at" <= ?');
});

test('a cleared upload cannot be finished, and can be started again', function () {
    $upload = leftUnfinished(['name' => 'shot.png', 'size' => 10, 'sha256' => hash('sha256', 'some bytes')]);

    clearAbandoned();

    expect(refusal(fn () => app(FinishUpload::class)->handle($upload->actor, $upload->id)))
        ->toBe(['upload' => ["There's no upload with that id. Start the upload again."]]);

    $again = app(StartUpload::class)->handle($upload->actor, 'shot.png', 10, $upload->sha256);

    expect($again->upload->id)->not->toBe($upload->id)
        ->and($again->url)->not->toBeNull();
});

test('a file that cannot be deleted keeps its record, is reported, and is tried again next time', function () {
    Exceptions::fake();
    $stuck = leftUnfinished();
    $next = leftUnfinished();
    fileWritten($next->putPath());
    // A folder where the file would be can't be deleted as a file.
    Upload::disk()->makeDirectory($stuck->putPath());

    clearAbandoned();

    expect(Upload::query()->sole()->id)->toBe($stuck->id);
    Upload::disk()->assertMissing($next->putPath());
    Exceptions::assertReported(UnableToDeleteFile::class);
    Exceptions::assertReportedCount(1);

    Upload::disk()->deleteDirectory($stuck->putPath());
    clearAbandoned();

    expect(Upload::query()->count())->toBe(0);
});

test('old files in incoming that no unfinished upload needs are deleted, and nothing else', function () {
    $finished = Upload::factory()->create();
    $renewed = leftUnfinished(['expires_at' => now()->addMinutes(Upload::URL_MINUTES)]);
    $unrecorded = (string) Str::uuid7();

    $stray = [
        fileWritten(Str::replaceStart('uploads/', 'incoming/', $finished->path)),
        fileWritten("incoming/{$unrecorded}.png", now()->subDay()),
        fileWritten('incoming/not-a-uuid.txt'),
    ];
    $kept = [
        fileWritten('incoming/'.Str::uuid7().'.png', now()->subDay()->addSecond()),
        fileWritten($renewed->putPath()),
        fileWritten($finished->path),
        fileWritten("uploads/{$unrecorded}.png"),
        fileWritten('elsewhere/old.txt'),
        fileWritten('old.txt'),
        fileWritten('incoming/folder/old.txt'),
    ];

    clearAbandoned();

    Upload::disk()->assertMissing($stray);
    expect(Upload::disk()->allFiles())->toEqualCanonicalizing($kept)
        ->and(Upload::query()->count())->toBe(2);
});

test('a stray file that fails is reported, and the others are still deleted', function () {
    Exceptions::fake();
    fileWritten('incoming/one.txt');
    fileWritten('incoming/two.txt');
    $failed = false;
    DB::listen(function (QueryExecuted $query) use (&$failed): void {
        // Fail the first look for a record that needs a file.
        if (! $failed && str_starts_with($query->sql, 'select exists')) {
            $failed = true;

            throw new RuntimeException('The look failed.');
        }
    });

    clearAbandoned();

    expect(Upload::disk()->allFiles())->toBe(['incoming/one.txt']);
    Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'The look failed.');
    Exceptions::assertReportedCount(1);
});

test('on R2 the file is deleted before its record, and nothing else is asked for', function () {
    $requests = [];
    $abandoned = null;
    useR2Disk(function (CommandInterface $command) use (&$requests, &$abandoned) {
        $requests[] = [$command->getName(), $command['Key'], $abandoned->fresh() !== null, DB::transactionLevel()];

        return Create::promiseFor(new Result);
    });
    $abandoned = leftUnfinished();
    $recent = leftUnfinished(['expires_at' => now()->subHour()]);
    $finished = Upload::factory()->create(['expires_at' => now()->subYear()]);
    $outside = DB::transactionLevel();

    clearAbandoned();

    // One more transaction than outside: the row's lock is still held as its file is deleted.
    expect($requests)->toBe([['DeleteObject', $abandoned->path, true, $outside + 1]])
        ->and(Upload::query()->pluck('id')->all())->toEqualCanonicalizing([$recent->id, $finished->id]);
});

test('on R2 a delete that is refused keeps that record, and the others are still cleared', function () {
    Exceptions::fake();
    $refused = null;
    useR2Disk(function (CommandInterface $command) use (&$refused) {
        return $command['Key'] === $refused->path
            ? Create::rejectionFor(new S3Exception('Forbidden', $command, ['response' => new Response(403)]))
            : Create::promiseFor(new Result);
    });
    $refused = leftUnfinished();
    leftUnfinished();

    clearAbandoned();

    expect(Upload::query()->sole()->id)->toBe($refused->id);
    Exceptions::assertReported(UnableToDeleteFile::class);
    Exceptions::assertReportedCount(1);
});

test('the clearing is scheduled once a day', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn (Event $event): bool => $event->description === 'clear-abandoned-uploads');

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 3 * * *');

    $upload = leftUnfinished();
    $events->first()->run(app());

    expect($upload->fresh())->toBeNull();
});

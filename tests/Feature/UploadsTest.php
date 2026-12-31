<?php

use App\Actions\Uploads\FinishUpload;
use App\Actions\Uploads\StartedUpload;
use App\Actions\Uploads\StartUpload;
use App\Contracts\Actor;
use App\Models\Program;
use App\Models\Upload;
use App\Models\User;
use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('files');
    $this->person = User::factory()->create();
});

function startUpload(Actor $actor, string $contents = 'some bytes', string $name = 'shot.png'): StartedUpload
{
    return app(StartUpload::class)->handle($actor, $name, strlen($contents), hash('sha256', $contents));
}

/**
 * Put a file on the disk where the upload's PUT would.
 */
function sendFile(Upload $upload, string $contents = 'some bytes'): void
{
    Upload::disk()->put($upload->putPath(), $contents);
}

function finishUpload(Actor $actor, string $id): Upload
{
    return app(FinishUpload::class)->handle($actor, $id);
}

/**
 * Storage::fake() makes up its own signed URLs, so these use the real local disk, with its folder moved.
 */
describe('through the signed URL', function () {
    beforeEach(function () {
        $this->root = storage_path('framework/testing/disks/uploads');

        File::deleteDirectory($this->root);
        config(['filesystems.disks.files.root' => $this->root]);
        Storage::forgetDisk('files');
    });

    afterEach(function () {
        File::deleteDirectory($this->root);
    });

    test('start, PUT and finish keep the file and record it', function () {
        $bytes = "\x89PNG\r\n\x00".random_bytes(64);

        $started = startUpload($this->person, $bytes);

        expect($started->headers)->toBe([])
            ->and($started->expiresAt->getTimestamp())->toBeGreaterThan(now()->addMinutes(14)->getTimestamp())
            ->and($started->upload->finished_at)->toBeNull();

        $this->call('PUT', $started->url, content: $bytes)->assertNoContent();
        finishUpload($this->person, $started->upload->id);

        $upload = Upload::query()->sole();
        expect($upload->only(['id', 'actor_type', 'actor_id', 'name', 'mime_type', 'size', 'sha256', 'path']))->toBe([
            'id' => $started->upload->id,
            'actor_type' => 'user',
            'actor_id' => $this->person->id,
            'name' => 'shot.png',
            'mime_type' => 'image/png',
            'size' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
            'path' => "uploads/{$upload->id}.png",
        ])
            ->and($upload->finished_at)->not->toBeNull()
            ->and(Upload::disk()->allFiles())->toBe([$upload->path])
            ->and(Upload::disk()->get($upload->path))->toBe($bytes);
    });

    test('using the URL again after finishing leaves the recorded file as it was', function () {
        $started = startUpload($this->person);
        $this->call('PUT', $started->url, content: 'some bytes')->assertNoContent();
        $upload = finishUpload($this->person, $started->upload->id);

        $this->call('PUT', $started->url, content: 'other text')->assertNoContent();
        finishUpload($this->person, $upload->id);

        expect(Upload::disk()->get($upload->path))->toBe('some bytes');
    });
});

test('finishing is refused until the right file has arrived', function (?string $sent, string $message) {
    $upload = startUpload($this->person)->upload;

    if ($sent !== null) {
        sendFile($upload, $sent);
    }

    expect(refusal(fn () => finishUpload($this->person, $upload->id))['upload'][0])->toContain($message)
        ->and($upload->fresh()->finished_at)->toBeNull();
    Upload::disk()->assertMissing($upload->path);

    sendFile($upload);
    expect(finishUpload($this->person, $upload->id)->finished_at)->not->toBeNull();
})->with([
    'nothing sent' => [null, "hasn't arrived yet"],
    'too short' => ['some', '4 bytes are there, not 10'],
    'too long' => ['some bytes and more', '19 bytes are there, not 10'],
    'the right size, but other contents' => ['other text', "doesn't match the SHA-256"],
]);

test('a file that matches its SHA-256 but not the size given is refused', function () {
    $upload = app(StartUpload::class)->handle($this->person, 'shot.png', 11, hash('sha256', 'some bytes'))->upload;
    sendFile($upload);

    expect(refusal(fn () => finishUpload($this->person, $upload->id))['upload'][0])->toContain('10 bytes are there, not 11')
        ->and($upload->fresh()->finished_at)->toBeNull();
});

test('starting an unfinished file again gives the same upload with a new expiry', function () {
    $this->travelTo('2026-12-29 09:00:00');
    $first = startUpload($this->person, name: "caf\u{E9}.png");
    $this->travel(5)->minutes();

    $again = app(StartUpload::class)->handle($this->person, "  cafe\u{301}.png ", 10, strtoupper(hash('sha256', 'some bytes')));

    expect($again->upload->id)->toBe($first->upload->id)
        ->and($again->url)->not->toBeNull()->not->toBe($first->url)
        ->and($again->expiresAt->toDateTimeString())->toBe('2026-12-29 09:20:00')
        ->and($again->upload->fresh()->expires_at->toDateTimeString())->toBe('2026-12-29 09:20:00')
        ->and(Upload::query()->count())->toBe(1);
});

test('starting a finished file again gives no URL and changes nothing', function () {
    $upload = startUpload($this->person)->upload;
    sendFile($upload);
    finishUpload($this->person, $upload->id);
    $before = $upload->fresh()->getAttributes();
    $this->travel(5)->minutes();

    $again = startUpload($this->person);

    expect($again->upload->id)->toBe($upload->id)
        ->and([$again->url, $again->headers, $again->expiresAt])->toBe([null, [], null])
        ->and($upload->fresh()->getAttributes())->toBe($before)
        ->and(Upload::query()->count())->toBe(1);
});

test('two starts of one file at once share an upload, and the open transaction carries on', function () {
    $twin = null;
    $looked = false;
    DB::listen(function (QueryExecuted $query) use (&$twin, &$looked): void {
        // The other start saves its row just after this one has looked and found none.
        if (! $looked && str_starts_with($query->sql, 'select * from "uploads"')) {
            $looked = true;
            $twin = Upload::factory()->unfinished()->by($this->person)->create([
                'name' => 'shot.png', 'size' => 10, 'sha256' => hash('sha256', 'some bytes'),
            ]);
        }
    });

    $started = DB::transaction(fn (): StartedUpload => startUpload($this->person));

    expect($twin)->not->toBeNull()
        ->and($started->upload->id)->toBe($twin->id)
        ->and($started->url)->not->toBeNull()
        ->and(Upload::query()->count())->toBe(1);
});

/**
 * Run something between a start's lookup of an unfinished upload and what it does next.
 */
function afterTheUploadIsLookedUp(Closure $meanwhile): void
{
    $done = false;
    DB::listen(function (QueryExecuted $query) use (&$done, $meanwhile): void {
        if (! $done && str_starts_with($query->sql, 'select * from "uploads"')) {
            $done = true;
            $meanwhile();
        }
    });
}

test('a start that read the upload just before it was finished gives no URL and leaves it alone', function () {
    $this->travelTo('2026-12-29 09:00:00');
    $upload = startUpload($this->person)->upload;
    $this->travel(5)->minutes();
    afterTheUploadIsLookedUp(fn () => Upload::query()->whereKey($upload->id)->update(['finished_at' => now()]));

    $again = startUpload($this->person);

    expect($again->upload->id)->toBe($upload->id)
        ->and($again->upload->finished_at)->not->toBeNull()
        ->and([$again->url, $again->headers, $again->expiresAt])->toBe([null, [], null])
        ->and($upload->fresh()->expires_at->toDateTimeString())->toBe('2026-12-29 09:15:00');
});

test('a start that read the upload just before it was deleted starts it afresh', function () {
    $upload = startUpload($this->person)->upload;
    afterTheUploadIsLookedUp(fn () => Upload::query()->whereKey($upload->id)->delete());

    $again = startUpload($this->person);

    expect($again->url)->not->toBeNull()
        ->and($again->upload->id)->not->toBe($upload->id)
        ->and(Upload::query()->sole()->id)->toBe($again->upload->id);
});

test('finishing locks the upload, so that two finishes at once take turns', function () {
    $upload = startUpload($this->person)->upload;
    sendFile($upload);
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (preg_match('/from "uploads".* for update$/', $query->sql) === 1) {
            $locks[] = $query->sql;
        }
    });

    finishUpload($this->person, $upload->id);

    expect($locks)->toHaveCount(1);
});

test('a finish that is rolled back keeps the file that was sent, and can be done again', function () {
    $upload = startUpload($this->person)->upload;
    sendFile($upload);

    expect(fn () => DB::transaction(function () use ($upload): void {
        finishUpload($this->person, $upload->id);

        throw new RuntimeException('Rolled back.');
    }))->toThrow(RuntimeException::class, 'Rolled back.');

    Upload::disk()->assertExists($upload->putPath());
    expect($upload->fresh()->finished_at)->toBeNull()
        ->and(finishUpload($this->person, $upload->id)->finished_at)->not->toBeNull()
        ->and(Upload::disk()->allFiles())->toBe([$upload->path]);
});

test('finishing again changes nothing, and does not look at the file', function () {
    $upload = startUpload($this->person)->upload;
    sendFile($upload);
    $first = finishUpload($this->person, $upload->id)->fresh();
    Upload::disk()->delete($first->path);
    $this->travel(5)->minutes();

    $again = finishUpload($this->person, $upload->id);

    expect($again->getAttributes())->toBe($first->getAttributes())
        ->and(Upload::query()->count())->toBe(1);
});

test('only whoever started an upload can finish it, and to anyone else there is none', function () {
    $upload = startUpload($this->person)->upload;
    sendFile($upload);
    $unknown = ['upload' => ["There's no upload with that id. Start the upload again."]];
    $program = Program::factory()->create(['id' => $this->person->id]);

    foreach ([
        [User::factory()->create(), $upload->id],
        [$program, $upload->id],
        [$this->person, (string) Str::uuid7()],
        [$this->person, 'not-an-id'],
        [$this->person, ''],
    ] as [$actor, $id]) {
        expect(refusal(fn () => finishUpload($actor, $id)))->toBe($unknown);
    }

    // The open transaction still works.
    expect($upload->fresh()->finished_at)->toBeNull()
        ->and(finishUpload($this->person, $upload->id)->finished_at)->not->toBeNull();
});

test('a program can upload, with no issue', function () {
    $program = Program::factory()->create();
    $upload = startUpload($program)->upload;
    sendFile($upload);

    expect(finishUpload($program, $upload->id)->actor->is($program))->toBeTrue();
});

test('the same file from two people, or under two names, is separate uploads with separate files', function () {
    $mine = startUpload($this->person)->upload;
    $theirs = startUpload(User::factory()->create())->upload;
    $renamed = startUpload($this->person, name: 'other.png')->upload;

    expect(collect([$mine, $theirs, $renamed])->pluck('id')->unique())->toHaveCount(3)
        ->and(collect([$mine, $theirs, $renamed])->pluck('path')->unique())->toHaveCount(3);
});

test('a name, size or hash that is not allowed is refused and saves nothing', function (string $field, string $name, int $size, ?string $sha256, string $message) {
    $errors = refusal(fn () => app(StartUpload::class)->handle($this->person, $name, $size, $sha256 ?? str_repeat('a', 64)));

    expect(array_keys($errors))->toBe([$field])
        ->and($errors[$field][0])->toContain($message)
        ->and(Upload::query()->count())->toBe(0);
})->with([
    'a path up' => ['name', '../a.png', 1, null, 'slash'],
    'a backslash' => ['name', 'a\\b.png', 1, null, 'slash'],
    'a null byte' => ['name', "a\0b.png", 1, null, 'control characters'],
    'a line break' => ['name', "a\nb.png", 1, null, 'control characters'],
    'a direction override' => ['name', "a\u{202E}gnp.png", 1, null, 'direction'],
    'a direction isolate' => ['name', "a\u{2066}b.png", 1, null, 'direction'],
    'bad UTF-8' => ['name', "a\xff.png", 1, null, 'UTF-8'],
    '256 characters' => ['name', str_repeat('a', 252).'.png', 1, null, '255 characters'],
    'only an extension' => ['name', '.png', 1, null, 'ending in'],
    'no extension' => ['name', 'png', 1, null, 'ending in'],
    'an empty name' => ['name', '  ', 1, null, 'ending in'],
    'SVG' => ['name', 'a.svg', 1, null, 'ending in'],
    'HTML' => ['name', 'a.html', 1, null, 'ending in'],
    'nothing in it' => ['size', 'a.png', 0, null, 'between 1 byte and 25 MB'],
    'one byte over' => ['size', 'a.png', 25 * 1024 * 1024 + 1, null, 'between 1 byte and 25 MB'],
    'a short hash' => ['sha256', 'a.png', 1, str_repeat('a', 63), '64 hex characters'],
    'a hash that is not hex' => ['sha256', 'a.png', 1, str_repeat('g', 64), '64 hex characters'],
]);

test('spaces, accents, emoji, capitals, the longest name and the largest size are accepted', function (string $name, int $size) {
    $upload = app(StartUpload::class)->handle($this->person, $name, $size, str_repeat('a', 64))->upload->fresh();

    expect($upload->name)->toBe($name)
        ->and($upload->path)->toBe("uploads/{$upload->id}.png");
})->with([
    'spaces, accents and emoji' => ["Screenshot \u{E9} \u{1F600}.PNG", 1],
    '255 characters' => [str_repeat('é', 251).'.png', 1],
    'exactly the limit' => ['a.png', 25 * 1024 * 1024],
]);

test('each kind of file is recorded with its own type', function (string $extension, string $type) {
    expect(startUpload($this->person, name: "file.{$extension}")->upload->mime_type)->toBe($type);
})->with([
    ['png', 'image/png'],
    ['jpg', 'image/jpeg'],
    ['jpeg', 'image/jpeg'],
    ['gif', 'image/gif'],
    ['webp', 'image/webp'],
    ['pdf', 'application/pdf'],
    ['txt', 'text/plain'],
    ['log', 'text/plain'],
    ['md', 'text/markdown'],
    ['csv', 'text/csv'],
    ['json', 'application/json'],
    ['docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    ['ics', 'text/calendar'],
    ['eml', 'message/rfc822'],
]);

test('a calendar file or an email is only ever downloaded, on both disks', function (string $name) {
    $upload = startUpload($this->person, name: $name)->upload;
    sendFile($upload);
    finishUpload($this->person, $upload->id);
    $upload->refresh();

    expect($upload->opensInBrowser())->toBeFalse();
    $sent = $this->actingAs($this->person)->get("/uploads/{$upload->id}")->assertOk();
    expect($sent->headers->get('Content-Disposition'))->toStartWith('attachment;')
        ->and($sent->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($sent->headers->get('Content-Security-Policy'))->toContain('sandbox');

    useR2Disk();
    parse_str((string) parse_url((string) $upload->signedUrl(), PHP_URL_QUERY), $query);
    expect($query['response-content-disposition'])->toStartWith('attachment;');
})->with(['party.ics', 'reply.eml']);

test('on R2 the SHA-256 is signed into the URL and has to be sent, with no network', function () {
    useR2Disk();

    $started = startUpload($this->person);
    parse_str((string) parse_url($started->url, PHP_URL_QUERY), $query);

    expect($started->url)->toStartWith("https://example.r2.cloudflarestorage.com/test-bucket/uploads/{$started->upload->id}.png?")
        ->and(explode(';', $query['X-Amz-SignedHeaders']))->toContain('x-amz-checksum-sha256')
        ->and($started->headers)->toHaveKey('x-amz-checksum-sha256', base64_encode(hash('sha256', 'some bytes', true)))
        ->toHaveKey('Content-Type', 'image/png')
        ->and(array_map(strtolower(...), array_keys($started->headers)))->not->toContain('host');
});

test('on R2 finishing checks that the file is there at the right size, with HEAD requests only', function () {
    $length = null;
    $requests = [];
    useR2Disk(function (CommandInterface $command) use (&$length, &$requests) {
        $requests[] = $command->getName();

        return $length === null
            ? Create::rejectionFor(new S3Exception('Not found', $command, ['response' => new Response(404)]))
            : Create::promiseFor(new Result(['ContentLength' => $length]));
    });
    $upload = startUpload($this->person)->upload;

    expect(refusal(fn () => finishUpload($this->person, $upload->id))['upload'][0])->toContain("hasn't arrived yet");

    $length = 9;
    expect(refusal(fn () => finishUpload($this->person, $upload->id))['upload'][0])->toContain('9 bytes are there, not 10')
        ->and($upload->fresh()->finished_at)->toBeNull();

    $length = 10;
    expect(finishUpload($this->person, $upload->id)->finished_at)->not->toBeNull()
        ->and(array_unique($requests))->toBe(['HeadObject']);
});

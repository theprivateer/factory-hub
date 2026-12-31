<?php

use App\Actions\Uploads\ClearAbandonedUploads;
use App\Actions\Uploads\FinishUpload;
use App\Actions\Uploads\StartUpload;
use App\Actions\Uploads\StoreBase64File;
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
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToWriteFile;

beforeEach(function () {
    Storage::fake('files');
    $this->person = User::factory()->create();
});

function storeAsBase64(Actor $actor, string $bytes = 'some bytes', string $name = 'shot.png'): Upload
{
    return app(StoreBase64File::class)->handle($actor, $name, base64_encode($bytes));
}

/**
 * Run something once, just after the upload's record is first inserted.
 */
function afterTheRecordIsInserted(Closure $meanwhile): void
{
    $done = false;
    DB::listen(function (QueryExecuted $query) use (&$done, $meanwhile): void {
        if (! $done && str_starts_with($query->sql, 'insert into "uploads"')) {
            $done = true;
            $meanwhile();
        }
    });
}

/**
 * An answer from R2 that refuses a request.
 */
function refusedByR2(CommandInterface $command): mixed
{
    return Create::rejectionFor(new S3Exception('Forbidden', $command, ['response' => new Response(403)]));
}

function tooBigForBase64(): string
{
    return 'can be '.(Upload::BASE64_MAX_BYTES / 1024 / 1024).' MB at most. Use the three-step upload';
}

test('a file sent as base64 is stored and served like any upload', function () {
    $bytes = "\x89PNG\r\n\x00".random_bytes(64);

    $returned = storeAsBase64($this->person, $bytes);

    $upload = Upload::query()->sole();
    expect($returned->id)->toBe($upload->id)
        ->and($upload->only(['actor_type', 'actor_id', 'name', 'mime_type', 'size', 'sha256', 'path']))->toBe([
            'actor_type' => 'user',
            'actor_id' => $this->person->id,
            'name' => 'shot.png',
            'mime_type' => 'image/png',
            'size' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
            'path' => "uploads/{$upload->id}.png",
        ])
        ->and($upload->finished_at)->not->toBeNull()
        ->and($returned->markdown())->toBe("![shot.png](/uploads/{$upload->id})")
        ->and(Upload::disk()->allFiles())->toBe([$upload->path])
        ->and(Upload::disk()->get($upload->path))->toBe($bytes);

    $served = $this->actingAs($this->person)->get("/uploads/{$upload->id}")->assertOk();
    expect($served->streamedContent())->toBe($bytes);
});

test('a file whose size is not the one given is refused with both, and saves nothing', function () {
    $errors = refusal(fn () => app(StoreBase64File::class)->handle($this->person, 'note.txt', base64_encode('hello'), size: 6));

    expect($errors)->toBe(['size' => ['The size given is 6 bytes, but the content decodes to 5. Encode the file again and send all of it.']])
        ->and(Upload::query()->count())->toBe(0)
        ->and(app(StoreBase64File::class)->handle($this->person, 'note.txt', base64_encode('hello'), size: 5)->finished_at)->not->toBeNull();
});

test('an image has to be whole only when asked, and only when its name says it is one', function () {
    $broken = base64_encode("\x89PNG\r\n\x1a\ncut");
    $errors = refusal(fn () => app(StoreBase64File::class)->handle($this->person, 'shot.png', $broken, wholeImage: true));

    expect($errors)->toBe(['content' => ["This file is broken or cut short, or isn't the image its name says. Check the file and its name, then send all of it again."]])
        ->and(Upload::query()->count())->toBe(0)
        ->and(Upload::disk()->allFiles())->toBe([])
        ->and(app(StoreBase64File::class)->handle($this->person, 'shot.png', $broken)->finished_at)->not->toBeNull()
        ->and(app(StoreBase64File::class)->handle($this->person, 'note.txt', $broken, wholeImage: true)->finished_at)->not->toBeNull();
});

test('compressed Flash named as an image is refused without being unzipped', function () {
    // PHP's own reading of an image's size would unzip these 8 MB into memory.
    $content = base64_encode('CWS'."\x09".pack('V', 8 * 1024 * 1024 + 8).gzcompress(str_repeat("\0", 8 * 1024 * 1024)));
    memory_reset_peak_usage();
    $before = memory_get_usage();

    $errors = refusal(fn () => app(StoreBase64File::class)->handle($this->person, 'shot.png', $content, wholeImage: true));

    expect(memory_get_peak_usage() - $before)->toBeLessThan(4 * 1024 * 1024)
        ->and(array_keys($errors))->toBe(['content'])
        ->and(Upload::query()->count())->toBe(0);
});

test('a write that fails is logged without the file\'s contents, even in its trace', function (bool $r2) {
    config(['app.debug' => false]);
    $logged = [];
    Event::listen(function (MessageLogged $message) use (&$logged): void {
        $logged[] = $message->message.' '.($message->context['exception'] ?? '');
    });

    if ($r2) {
        useR2Disk(fn (CommandInterface $command) => refusedByR2($command));
    } else {
        // A folder where the file goes, so that the write fails.
        afterTheRecordIsInserted(fn () => Upload::disk()->makeDirectory(Upload::query()->sole()->path));
    }

    $bytes = 'Zebra crossings at dawn, and other private words.';
    $token = mcpToken();

    // With this off, a trace shows the first 15 characters of each argument. PHP's production settings turn it on.
    $ignoresArguments = ini_set('zend.exception_ignore_args', '0');

    try {
        $said = toolError($token, 'upload_file', ['name' => 'notes.txt', 'content' => base64_encode($bytes)]);
        // The setting is put back as it was.
        $after = ini_get('zend.exception_ignore_args');
    } finally {
        ini_set('zend.exception_ignore_args', (string) $ignoresArguments);
    }

    expect($said)->toBe('An internal server error occurred.')
        ->and($after)->toBe('0')
        ->and($logged)->toHaveCount(1)
        ->and($logged[0])->toContain('UnableToWriteFile')
        ->and($logged[0])->toContain('StoreBase64File->write(')
        ->and(str_contains($logged[0], substr($bytes, 0, 15)))->toBeFalse('The log has the contents.')
        ->and(str_contains($logged[0], substr(base64_encode($bytes), 0, 15)))->toBeFalse('The log has the base64.');
})->with([
    'the local disk' => [false],
    'R2' => [true],
]);

test('a program can send a file as base64', function () {
    $program = Program::factory()->create();

    $upload = storeAsBase64($program);

    expect($upload->actor->is($program))->toBeTrue()
        ->and($upload->finished_at)->not->toBeNull();
});

test('a file of exactly the limit is stored', function (Closure $encode) {
    $bytes = str_repeat('a', Upload::BASE64_MAX_BYTES);

    $upload = app(StoreBase64File::class)->handle($this->person, 'big.txt', $encode($bytes));

    expect($upload->size)->toBe(Upload::BASE64_MAX_BYTES)
        ->and($upload->finished_at)->not->toBeNull()
        ->and(Upload::disk()->size($upload->path))->toBe(Upload::BASE64_MAX_BYTES);
})->with([
    'on one line' => [fn (string $bytes): string => base64_encode($bytes)],
    'wrapped in lines' => [fn (string $bytes): string => chunk_split(base64_encode($bytes), 76, "\r\n")],
]);

test('a file over the limit is refused, pointing to the three-step upload, and nothing is saved', function (Closure $content) {
    $errors = refusal(fn () => app(StoreBase64File::class)->handle($this->person, 'big.txt', $content()));

    expect(array_keys($errors))->toBe(['content'])
        ->and($errors['content'][0])->toContain(tooBigForBase64())
        ->and(Upload::query()->count())->toBe(0)
        ->and(Upload::disk()->allFiles())->toBe([]);
})->with([
    'one byte over once decoded' => [fn () => base64_encode(str_repeat('a', Upload::BASE64_MAX_BYTES + 1))],
    // Not base64, so getting the size message shows it was never decoded.
    'too long to be worth decoding' => [fn () => str_repeat('!', 2 * Upload::BASE64_MAX_BYTES + 1)],
]);

test('content that is not standard base64 is refused and saves nothing', function (string $content) {
    $errors = refusal(fn () => app(StoreBase64File::class)->handle($this->person, 'note.txt', $content));

    expect(array_keys($errors))->toBe(['content'])
        ->and($errors['content'][0])->toContain("isn't valid base64")
        ->and(Upload::query()->count())->toBe(0)
        ->and(Upload::disk()->allFiles())->toBe([]);
})->with([
    'plain text' => ['Hello, world!'],
    'a data URL' => ['data:text/plain;base64,aGVsbG8='],
    'the URL-safe characters' => ['-_-_'],
    'wrong padding' => ['aGVsbG8=='],
    'text after the padding' => ['aGVsbG8=aGk='],
]);

test('base64 that is wrapped or has no padding is accepted', function (string $content) {
    $upload = app(StoreBase64File::class)->handle($this->person, 'note.txt', $content);

    expect(Upload::disk()->get($upload->path))->toBe('hello');
})->with([
    'spaces and line breaks' => [" aGVs\r\nbG8=\n"],
    'no padding' => ['aGVsbG8'],
]);

test('an empty file is refused and saves nothing', function (string $content) {
    expect(refusal(fn () => app(StoreBase64File::class)->handle($this->person, 'note.txt', $content)))
        ->toBe(['content' => ['The file is empty.']])
        ->and(Upload::query()->count())->toBe(0);
})->with([
    'nothing' => [''],
    'only white space' => ["  \n "],
]);

test('a name that an upload cannot have is refused under name and saves nothing', function (string $name, string $message) {
    $errors = refusal(fn () => storeAsBase64($this->person, name: $name));

    expect(array_keys($errors))->toBe(['name'])
        ->and($errors['name'][0])->toContain($message)
        ->and(Upload::query()->count())->toBe(0)
        ->and(Upload::disk()->allFiles())->toBe([]);
})->with([
    'SVG' => ['a.svg', 'ending in'],
    'a slash' => ['a/b.png', 'slash'],
]);

test('sending a file again gives the same upload and writes nothing', function () {
    $upload = storeAsBase64($this->person);
    $before = $upload->fresh()->getAttributes();
    // Changed behind Hub's back, so that a second write would show.
    Upload::disk()->put($upload->path, 'changed');
    $this->travel(5)->minutes();

    $again = storeAsBase64($this->person);

    expect($again->id)->toBe($upload->id)
        ->and($again->getAttributes())->toBe($before)
        ->and(Upload::disk()->get($upload->path))->toBe('changed')
        ->and(Upload::query()->count())->toBe(1);
});

test('a file started the three-step way is finished by sending it as base64', function () {
    $started = app(StartUpload::class)->handle($this->person, 'shot.png', 10, hash('sha256', 'some bytes'));

    $upload = storeAsBase64($this->person);

    expect($upload->id)->toBe($started->upload->id)
        ->and($upload->finished_at)->not->toBeNull();
    $before = $upload->fresh()->getAttributes();
    $this->travel(5)->minutes();

    $finished = app(FinishUpload::class)->handle($this->person, $upload->id);

    expect($finished->getAttributes())->toBe($before)
        ->and(Upload::disk()->get($finished->path))->toBe('some bytes');
});

test('the same file sent twice at once is one upload, written once', function () {
    $requests = [];
    useR2Disk(function (CommandInterface $command) use (&$requests) {
        $requests[] = $command->getName();

        return Create::promiseFor(new Result);
    });
    $twin = null;
    afterTheRecordIsInserted(function () use (&$twin): void {
        $twin = storeAsBase64($this->person);
    });

    $upload = storeAsBase64($this->person);

    expect($twin)->not->toBeNull()
        ->and($upload->id)->toBe($twin->id)
        ->and($upload->finished_at)->not->toBeNull()
        ->and($requests)->toBe(['PutObject'])
        ->and(Upload::query()->count())->toBe(1);
});

test('on R2 the file is written by one request, with its type, while the record is locked', function () {
    $events = [];
    $sent = [];
    useR2Disk(function (CommandInterface $command) use (&$events, &$sent) {
        $events[] = $command->getName();
        $sent[] = [$command['Bucket'], $command['Key'], (string) $command['Body'], $command['ContentType'], DB::transactionLevel()];

        return Create::promiseFor(new Result);
    });
    DB::listen(function (QueryExecuted $query) use (&$events): void {
        if (preg_match('/from "uploads".* for update$/', $query->sql) === 1) {
            $events[] = 'lock';
        }
    });
    $outside = DB::transactionLevel();

    $upload = storeAsBase64($this->person, '# Notes', 'notes.md');

    expect($events)->toBe(['lock', 'PutObject'])
        ->and($sent)->toBe([['test-bucket', "uploads/{$upload->id}.md", '# Notes', 'text/markdown', $outside + 1]])
        ->and($upload->finished_at)->not->toBeNull();
});

test('a file that R2 refuses leaves the upload unfinished, to be sent again', function (bool $throws) {
    $refuse = true;
    useR2Disk(function (CommandInterface $command) use (&$refuse) {
        return $refuse ? refusedByR2($command) : Create::promiseFor(new Result);
    });
    config(['filesystems.disks.files_r2.throw' => $throws]);
    Storage::forgetDisk('files_r2');

    // UnableToWriteFile is a RuntimeException too, so only the message shows which of the two it was.
    expect(fn () => storeAsBase64($this->person))->toThrow(
        $throws ? UnableToWriteFile::class : RuntimeException::class,
        $throws ? null : "The file couldn't be written to the disk.",
    );

    $left = Upload::query()->sole();
    expect($left->finished_at)->toBeNull();

    $refuse = false;
    $upload = storeAsBase64($this->person);

    expect($upload->id)->toBe($left->id)
        ->and($upload->finished_at)->not->toBeNull();
})->with([
    'the disk throws, as it is set up' => [true],
    'the disk only returns false' => [false],
]);

test('a file the local disk cannot write leaves the upload unfinished', function () {
    // A folder where the file goes, so that the write fails.
    afterTheRecordIsInserted(fn () => Upload::disk()->makeDirectory(Upload::query()->sole()->path));

    expect(fn () => storeAsBase64($this->person))->toThrow(UnableToWriteFile::class);
    expect(Upload::query()->sole()->finished_at)->toBeNull();
});

test('a file whose record cannot be saved as finished is cleared later with its record', function () {
    Upload::updating(fn () => throw new RuntimeException('Not saved.'));

    expect(fn () => storeAsBase64($this->person))->toThrow(RuntimeException::class, 'Not saved.');

    $left = Upload::query()->sole();
    expect($left->finished_at)->toBeNull();
    Upload::disk()->assertExists($left->path);

    $this->travel(2)->days();
    app(ClearAbandonedUploads::class)->handle();

    expect(Upload::query()->count())->toBe(0)
        ->and(Upload::disk()->allFiles())->toBe([]);
});

test('sending an abandoned file finishes it, and it is then not cleared', function () {
    $started = app(StartUpload::class)->handle($this->person, 'shot.png', 10, hash('sha256', 'some bytes'));
    $this->travel(3)->days();

    $upload = storeAsBase64($this->person);
    app(ClearAbandonedUploads::class)->handle();

    expect($upload->id)->toBe($started->upload->id)
        ->and(Upload::query()->sole()->finished_at)->not->toBeNull()
        ->and(Upload::disk()->get($upload->path))->toBe('some bytes');
});

test('a record deleted before it can be locked is started afresh', function () {
    $deleted = null;
    afterTheRecordIsInserted(function () use (&$deleted): void {
        $deleted = Upload::query()->sole()->id;
        Upload::query()->whereKey($deleted)->delete();
    });

    $upload = storeAsBase64($this->person);

    expect($deleted)->not->toBeNull()
        ->and($upload->id)->not->toBe($deleted)
        ->and(Upload::query()->sole()->id)->toBe($upload->id)
        ->and($upload->finished_at)->not->toBeNull()
        ->and(Upload::disk()->get($upload->path))->toBe('some bytes');
});

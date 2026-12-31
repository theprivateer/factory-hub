<?php

use App\Models\Program;
use App\Models\Project;
use App\Models\Upload;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('files');
    $this->travelTo('2026-12-30 09:00:00');
    $this->token = mcpToken();
    $this->file = fn (string $bytes = 'some bytes', string $name = 'shot.png'): array => [
        'name' => $name, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
    ];
});

/**
 * Storage::fake() makes up its own signed URLs, so this uses the real local disk, with its folder moved.
 */
describe('through the signed URL', function () {
    beforeEach(function () {
        $this->root = storage_path('framework/testing/disks/api-uploads');

        File::deleteDirectory($this->root);
        config(['filesystems.disks.files.root' => $this->root]);
        Storage::forgetDisk('files');
    });

    afterEach(function () {
        File::deleteDirectory($this->root);
    });

    test('start, PUT and finish give Markdown that shows the file on an issue', function () {
        Project::factory()->create(['key' => 'HUB']);
        User::factory()->create(['email' => 'ada@example.com']);
        config(['hub.admin.email' => 'ada@example.com']);
        $bytes = "Some notes.\n";

        $started = askApi($this->token, 'POST', 'uploads', ($this->file)($bytes, 'notes.txt'))->assertOk()->json();
        asANewRequest();
        // As the caller does: the headers given, and no token.
        $this->call('PUT', $started['url'], content: $bytes)->assertNoContent();
        $finished = askApi($this->token, 'POST', "uploads/{$started['id']}/finish")->assertOk()->json();
        $upload = Upload::query()->sole();
        $markdown = "[notes.txt](/uploads/{$upload->id})";

        expect($finished)->toBe([
            'id' => $upload->id,
            'name' => 'notes.txt',
            'mime_type' => 'text/plain',
            'size' => strlen($bytes),
            'url' => url("/uploads/{$upload->id}"),
            'markdown' => $markdown,
        ])
            ->and($upload->actor->is(Program::query()->sole()))->toBeTrue()
            ->and(Upload::disk()->get($upload->path))->toBe($bytes)
            ->and(askApi($this->token, 'POST', "uploads/{$upload->id}/finish")->assertOk()->json())->toBe($finished);

        askApi($this->token, 'POST', 'issues', ['project' => 'HUB', 'title' => 'The kettle leaks', 'description' => "See {$markdown}"])->assertCreated();

        expect(array_column(toolData($this->token, 'get_issue', ['id' => 'HUB-1'])['files'], 'id'))->toBe([$upload->id]);
    });
});

test('starting on a local disk gives no headers, as an object', function () {
    $response = askApi($this->token, 'POST', 'uploads', ($this->file)())->assertOk();
    $data = $response->json();
    $upload = Upload::query()->sole();

    expect(array_keys($data))->toBe(['id', 'name', 'finished', 'url', 'headers', 'expires_at', 'markdown'])
        ->and([$data['id'], $data['name'], $data['finished'], $data['markdown']])->toBe([$upload->id, 'shot.png', false, null])
        ->and($data['url'])->toBeString()
        ->and($data['expires_at'])->toBe('2026-12-30T09:15:00Z')
        ->and($response->getContent())->toContain('"headers":{}')
        ->not->toContain($this->token);
});

test('on R2 it gives the signed address and headers, and no token', function () {
    useR2Disk();

    $response = askApi($this->token, 'POST', 'uploads', ($this->file)())->assertOk();
    $data = $response->json();

    expect($data['url'])->toStartWith('https://example.r2.cloudflarestorage.com/test-bucket/uploads/')
        // Just the two docs/api.md shows.
        ->and(array_keys($data['headers']))->toBe(['Content-Type', 'x-amz-checksum-sha256'])
        ->and($data['headers'])->toHaveKey('Content-Type', 'image/png')
        ->toHaveKey('x-amz-checksum-sha256', base64_encode(hash('sha256', 'some bytes', true)))
        // One at a time: several needles after `not` only fail when all of them are there.
        ->and($response->getContent())
        ->not->toContain($this->token)
        ->not->toContain('Authorization')
        ->not->toContain('Bearer');
});

test('a file already uploaded comes back finished, with its Markdown and nowhere to send it', function () {
    $upload = Upload::factory()->by(Program::query()->sole())->create([
        'name' => 'shot.png', 'size' => 10, 'sha256' => hash('sha256', 'some bytes'),
    ]);

    $response = askApi($this->token, 'POST', 'uploads', ($this->file)())->assertOk();

    expect($response->json())->toBe([
        'id' => $upload->id,
        'name' => 'shot.png',
        'finished' => true,
        'url' => null,
        'headers' => [],
        'expires_at' => null,
        'markdown' => "![shot.png](/uploads/{$upload->id})",
    ])
        ->and($response->getContent())->toContain('"headers":{}');
});

test('a calendar file and an email can be uploaded', function (string $name, string $type) {
    askApi($this->token, 'POST', 'uploads', ($this->file)(name: $name))->assertOk();

    expect(Upload::query()->sole()->mime_type)->toBe($type);
})->with([['party.ics', 'text/calendar'], ['reply.EML', 'message/rfc822']]);

test('finishing is refused too early, for another program and for an id there is not', function () {
    $mine = askApi($this->token, 'POST', 'uploads', ($this->file)())->json('id');
    $theirs = Upload::factory()->unfinished()->by(Program::factory()->create())->create()->id;
    $none = "There's no upload with that id. Start the upload again.";
    $refusal = fn (string $id): string => askApi($this->token, 'POST', "uploads/{$id}/finish")
        ->assertUnprocessable()
        ->json('errors.upload.0');

    expect($refusal($mine))->toContain("The file hasn't arrived yet.")
        ->and($refusal($theirs))->toBe($none)
        ->and($refusal('shot.png'))->toBe($none)
        ->and(Upload::query()->whereNotNull('finished_at')->count())->toBe(0);

});

// Laravel refuses it before any route sees it. curl asks for */* by default.
test("an API address that isn't UTF-8 is refused in JSON, whatever is asked for", function (string $address, string $accept) {
    asANewRequest();

    $this->call('POST', $address, server: ['HTTP_AUTHORIZATION' => "Bearer {$this->token}", 'HTTP_ACCEPT' => $accept])
        ->assertBadRequest()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonStructure(['message']);
})->with([
    'an id' => '/api/v1/uploads/%FF/finish',
    'with a letter of api encoded' => '/%61pi/v1/uploads/%FF/finish',
])->with(['text/html', '*/*']);

test('an address with a letter of api encoded reaches the route, and replies in JSON', function () {
    asANewRequest();

    $this->call('GET', '/%61pi/v1/labels', server: ['HTTP_ACCEPT' => 'text/html'])
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/json');
});

test('a file that is not allowed, or arguments that are wrong, are refused', function (array $changes, string $argument) {
    askApi($this->token, 'POST', 'uploads', [...($this->file)(), ...$changes])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($argument);

    expect(Upload::query()->count())->toBe(0);
})->with([
    'a kind not allowed' => [['name' => 'page.html'], 'name'],
    'a path' => [['name' => '../shot.png'], 'name'],
    'a blank name' => [['name' => ''], 'name'],
    'no size' => [['size' => null], 'size'],
    'a size as text' => [['size' => '10'], 'size'],
    'too big' => [['size' => 25 * 1024 * 1024 + 1], 'size'],
    'a short hash' => [['sha256' => 'abc'], 'sha256'],
    'base64' => [['content' => 'c29tZQ=='], 'content'],
]);

test('finishing takes no arguments and no query string', function (string $address, array $arguments, string $argument) {
    $id = askApi($this->token, 'POST', 'uploads', ($this->file)())->json('id');

    askApi($this->token, 'POST', "uploads/{$id}/{$address}", $arguments)->assertUnprocessable()->assertJsonValidationErrors($argument);
})->with([
    'an argument' => ['finish', ['name' => 'shot.png'], 'name'],
    'a query string' => ['finish?name=shot.png', [], 'query'],
]);

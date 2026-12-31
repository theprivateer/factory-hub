<?php

use App\Models\Issue;
use App\Models\Program;
use App\Models\Project;
use App\Models\Upload;
use App\Models\User;
use Aws\CommandInterface;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('files');
    $this->travelTo('2026-12-30 09:00:00');
    $this->token = mcpToken();
    // A real picture, 1 pixel each way.
    $this->png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    $this->started = fn (string $bytes = 'some bytes', string $name = 'shot.png'): array => [
        'name' => $name, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
    ];
});

/**
 * Storage::fake() makes up its own signed URLs, so this uses the real local disk, with its folder moved.
 */
describe('through the signed URL', function () {
    beforeEach(function () {
        $this->root = storage_path('framework/testing/disks/mcp-uploads');

        File::deleteDirectory($this->root);
        config(['filesystems.disks.files.root' => $this->root]);
        Storage::forgetDisk('files');
    });

    afterEach(function () {
        File::deleteDirectory($this->root);
    });

    test('start, PUT and finish give Markdown that shows the file on an issue', function () {
        Issue::factory()->inProject(Project::factory()->create(['key' => 'HUB']))->create();

        $started = toolData($this->token, 'start_upload', ($this->started)($this->png));
        asANewRequest();
        $this->call('PUT', $started['url'], content: $this->png)->assertNoContent();
        $result = askHubTool($this->token, 'finish_upload', ['id' => $started['id']])->json('result');
        $upload = Upload::query()->sole();
        $markdown = "![shot.png](/uploads/{$upload->id})";

        expect($result['content'][0]['text'])->toBe('shot.png is uploaded. Put markdown in a description or comment.')
            ->and($result['structuredContent'])->toBe([
                'id' => $upload->id,
                'name' => 'shot.png',
                'mime_type' => 'image/png',
                'size' => strlen($this->png),
                'url' => url("/uploads/{$upload->id}"),
                'markdown' => $markdown,
            ])
            ->and($upload->actor->is(Program::query()->sole()))->toBeTrue()
            ->and(Upload::disk()->get($upload->path))->toBe($this->png)
            ->and(toolData($this->token, 'finish_upload', ['id' => " {$upload->id} "]))->toBe($result['structuredContent']);

        toolData($this->token, 'add_comment', ['issue' => 'HUB-1', 'body' => "Here: {$markdown}"]);

        expect(array_column(toolData($this->token, 'list_comments', ['issue' => 'HUB-1'])['comments'][0]['files'], 'id'))->toBe([$upload->id]);
    });
});

test('start_upload on a local disk gives a command with no headers, and an object for them', function () {
    $response = askHubTool($this->token, 'start_upload', ($this->started)());
    $data = $response->json('result.structuredContent');
    $upload = Upload::query()->sole();

    expect(array_keys($data))->toBe(['id', 'name', 'finished', 'url', 'headers', 'command', 'expires_at', 'markdown'])
        ->and([$data['id'], $data['name'], $data['finished'], $data['markdown']])->toBe([$upload->id, 'shot.png', false, null])
        ->and($data['command'])->toBe("curl -g -fT '/path/to/shot.png' '{$data['url']}'")
        ->and($data['expires_at'])->toBe('2026-12-30T09:15:00Z')
        ->and($response->json('result.content.1.text'))->toContain('"headers":{}')
        ->and($response->getContent())->toContain('"headers":{}');
});

test('on R2 the command has every signed header, each quoted, and no token', function () {
    useR2Disk();

    $response = askHubTool($this->token, 'start_upload', ($this->started)());
    $data = $response->json('result.structuredContent');
    $checksum = base64_encode(hash('sha256', 'some bytes', true));

    expect($data['url'])->toStartWith('https://example.r2.cloudflarestorage.com/test-bucket/uploads/')
        ->and($data['headers'])->toHaveKey('Content-Type', 'image/png')->toHaveKey('x-amz-checksum-sha256', $checksum)
        ->and($data['command'])->toStartWith("curl -g -fT '/path/to/shot.png' ")
        ->toEndWith(" '{$data['url']}'")
        // One at a time: several needles after `not` only fail when all of them are there.
        ->and($response->getContent())
        ->not->toContain($this->token)
        ->not->toContain('Authorization')
        ->not->toContain('Bearer');

    foreach ($data['headers'] as $name => $value) {
        expect($data['command'])->toContain(" -H '{$name}: {$value}' ");
    }

    expect(substr_count($data['command'], ' -H '))->toBe(count($data['headers']));
});

test('a quote and a space in the name are safe in the command', function () {
    $data = toolData($this->token, 'start_upload', ($this->started)(name: "Sam's shot; rm.png"));

    expect($data['command'])->toStartWith("curl -g -fT '/path/to/Sam'\\''s shot; rm.png' '");
});

test('starting a file that is already uploaded gives its Markdown and nothing to run', function () {
    $sent = toolData($this->token, 'upload_file', ['name' => 'shot.png', 'content' => base64_encode($this->png)]);

    $data = toolData($this->token, 'start_upload', ($this->started)($this->png));

    expect($data)->toBe([
        'id' => $sent['id'],
        'name' => 'shot.png',
        'finished' => true,
        'url' => null,
        'headers' => [],
        'command' => null,
        'expires_at' => null,
        'markdown' => "![shot.png](/uploads/{$sent['id']})",
    ]);
});

test('finishing is refused too early, for someone else\'s upload and for an id there is not', function () {
    $mine = toolData($this->token, 'start_upload', ($this->started)())['id'];
    $theirs = Upload::factory()->unfinished()->by(User::factory()->create())->create()->id;
    $none = "There's no upload with that id. Start the upload again. Nothing was changed.";

    expect(toolError($this->token, 'finish_upload', ['id' => $mine]))->toContain("The file hasn't arrived yet.", 'Nothing was changed.')
        ->and(toolError($this->token, 'finish_upload', ['id' => $theirs]))->toBe($none)
        ->and(toolError($this->token, 'finish_upload', ['id' => 'shot.png']))->toBe($none)
        ->and(toolError($this->token, 'finish_upload', ['id' => [$mine]]))->toBe($none)
        ->and(Upload::query()->whereNotNull('finished_at')->count())->toBe(0);
});

test('upload_file stores the file and gives its Markdown, once however often it is sent', function () {
    $arguments = ['name' => 'shot.png', 'content' => base64_encode($this->png), 'size' => strlen($this->png)];

    $result = askHubTool($this->token, 'upload_file', $arguments)->json('result');
    $upload = Upload::query()->sole();

    expect($result['content'][0]['text'])->toBe('shot.png is uploaded. Put markdown in a description or comment.')
        ->and($result['structuredContent'])->toBe([
            'id' => $upload->id,
            'name' => 'shot.png',
            'mime_type' => 'image/png',
            'size' => strlen($this->png),
            'url' => url("/uploads/{$upload->id}"),
            'markdown' => "![shot.png](/uploads/{$upload->id})",
        ])
        ->and(Upload::disk()->get($upload->path))->toBe($this->png)
        ->and(toolData($this->token, 'upload_file', $arguments))->toBe($result['structuredContent'])
        ->and(Upload::query()->count())->toBe(1);
});

test('upload_file takes content longer than the other tools take as text', function () {
    $bytes = str_repeat('a', 80_000);

    $data = toolData($this->token, 'upload_file', ['name' => 'long.txt', 'content' => base64_encode($bytes)]);

    expect(strlen(base64_encode($bytes)))->toBeGreaterThan(100_000)
        ->and($data['size'])->toBe(80_000);
});

test('start_upload says how to write the path, apostrophes and all', function () {
    $tools = collect(askHub($this->token, 'tools/list')->json('result.tools'))->keyBy('name');

    expect($tools['start_upload']['description'])->toContain("replace /path/to with the file's folder, keeping the quotes, and write an apostrophe in the folder as '\\''.");
});

test('upload_file takes a file that is not an image as it is', function () {
    $data = toolData($this->token, 'upload_file', ['name' => 'notes.md', 'content' => base64_encode('# Notes')]);

    expect($data['markdown'])->toBe("[notes.md](/uploads/{$data['id']})");
});

test('upload_file refuses a damaged or wrong file, saves nothing and does not repeat it', function (string $name, Closure $content, array $more, string $message) {
    $logged = [];
    Event::listen(function (MessageLogged $entry) use (&$logged): void {
        $logged[] = $entry->message;
    });
    $content = $content($this->png);

    $said = toolError($this->token, 'upload_file', ['name' => $name, 'content' => $content, ...$more]);

    expect($said)->toContain($message, 'Nothing was changed.')
        ->not->toContain(substr($content, 0, 12))
        ->and($logged)->toBe([])
        ->and(Upload::query()->count())->toBe(0)
        ->and(Upload::disk()->allFiles())->toBe([]);
})->with([
    'the wrong size' => ['shot.png', fn (string $png): string => base64_encode($png), ['size' => 1], 'The size given is 1 bytes, but the content decodes to 70.'],
    'a size that is not one' => ['shot.png', fn (string $png): string => base64_encode($png), ['size' => 'big'], "\"big\" isn't a size."],
    'a PNG cut short' => ['shot.png', fn (string $png): string => base64_encode(substr($png, 0, -8)), [], "This file is broken or cut short, or isn't the image its name says. Check the file and its name, then send all of it again."],
    'text named .png' => ['shot.PNG', fn (): string => base64_encode('Some ordinary words.'), [], "isn't the image its name says."],
    'a bitmap named .png' => ['shot.png', fn (): string => base64_encode('BM'.str_repeat("\0", 12).pack('V', 40).pack('VV', 1, 1).pack('vv', 1, 24).str_repeat("\0", 24)), [], "isn't the image its name says."],
    'a data URL' => ['shot.png', fn (string $png): string => 'data:image/png;base64,'.base64_encode($png), [], "The content isn't valid base64."],
    'a kind that is not allowed' => ['page.html', fn (): string => base64_encode('<p>Some ordinary words.</p>'), [], 'A file needs a name ending in one of'],
]);

test('upload_file writes the file with no transaction of the tool\'s around it', function () {
    $levels = [];
    useR2Disk(function (CommandInterface $command) use (&$levels) {
        $levels[] = DB::transactionLevel();

        return Create::promiseFor(new Result);
    });
    $outside = DB::transactionLevel();

    toolData($this->token, 'upload_file', ['name' => 'notes.md', 'content' => base64_encode('# Notes')]);

    // Only the action's own, around the write.
    expect($levels)->toBe([$outside + 1]);
});

<?php

use App\Models\Issue;
use App\Models\Program;
use App\Models\Project;
use App\Models\Upload;
use App\Models\User;
use Aws\CommandInterface;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToReadFile;

beforeEach(function () {
    Storage::fake('files');
    $this->project = Project::factory()->create(['key' => 'HUB']);
    $this->token = mcpToken();
});

function pngBytes(): string
{
    return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
}

/**
 * The start of a PNG, which is all that's read to know what it is and how big.
 */
function pngOfSize(int $width, int $height): string
{
    $header = 'IHDR'.pack('NN', $width, $height)."\x08\x06\x00\x00\x00";

    return "\x89PNG\r\n\x1a\n".pack('N', 13).$header.pack('N', crc32($header));
}

/**
 * A finished upload of a name, with these bytes on the disk.
 *
 * @param  array<string, mixed>  $attributes
 */
function fileOf(string $name, ?string $bytes, array $attributes = []): Upload
{
    $extension = substr($name, strrpos($name, '.') + 1);
    $upload = Upload::factory()->create(['name' => $name, 'mime_type' => Upload::TYPES[$extension], 'size' => strlen((string) $bytes), ...$attributes]);

    if ($bytes !== null) {
        Upload::disk()->put($upload->path, $bytes);
    }

    return $upload;
}

test('the files of a text are its finished uploads, once each, in order, with or without a host', function () {
    [$first, $second] = [fileOf('a.png', 'a'), fileOf('b.txt', 'bb')];
    $unfinished = Upload::factory()->unfinished()->create();
    $unknown = '0198c1de-0000-7000-8000-000000000009';
    $description = implode("\n", [
        '![b](https://hub.example.com/uploads/'.strtoupper($second->id).')',
        "![a](/uploads/{$first->id})",
        "[again](/uploads/{$second->id})",
        "[gone](/uploads/{$unknown}) [half](/uploads/{$unfinished->id})",
        '![elsewhere](https://images.example.com/shot.png)',
    ]);
    Issue::factory()->inProject($this->project)->create(['description' => $description]);

    $files = toolData($this->token, 'get_issue', ['id' => 'HUB-1'])['files'];

    expect($files)->toBe([
        ['id' => $second->id, 'name' => 'b.txt', 'mime_type' => 'text/plain', 'size' => 2, 'url' => url("/uploads/{$second->id}")],
        ['id' => $first->id, 'name' => 'a.png', 'mime_type' => 'image/png', 'size' => 1, 'url' => url("/uploads/{$first->id}")],
    ]);
});

test('get_file shows an image, with the type its bytes are and no structured content', function (string $name, string $bytes, string $type) {
    $upload = fileOf($name, $bytes);

    $result = askHubTool($this->token, 'get_file', ['id' => strtoupper($upload->id)])->assertOk()->json('result');

    expect($result)->not->toHaveKey('structuredContent')
        ->and($result['isError'])->toBeFalse()
        ->and($result['content'])->toHaveCount(3)
        ->and($result['content'][0]['text'])->toBe("{$name}, shown below. download_url works for 15 minutes.")
        ->and($result['content'][2])->toBe(['type' => 'image', 'data' => base64_encode($bytes), 'mimeType' => $type]);

    $data = json_decode($result['content'][1]['text'], true);

    expect(array_keys($data))->toBe(['id', 'name', 'mime_type', 'size', 'url', 'download_url'])
        ->and($data['url'])->toBe(url("/uploads/{$upload->id}"))
        ->and($data['download_url'])->toContain('expiration=');
})->with([
    'png' => ['shot.png', pngBytes(), 'image/png'],
    'gif' => ['a.gif', (string) base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw=='), 'image/gif'],
    'webp' => ['a.webp', (string) base64_decode('UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEADsD+JaQAA3AAAAAA'), 'image/webp'],
    'jpeg' => ['a.jpg', "\xFF\xD8\xFF\xC0\x00\x0B\x08\x00\x01\x00\x01\x01\x01\x11\x00\xFF\xD9", 'image/jpeg'],
    'a PNG named .jpg' => ['a.jpg', pngBytes(), 'image/png'],
    'exactly 5 MB' => ['big.png', str_pad(pngBytes(), 5 * 1024 * 1024, "\0"), 'image/png'],
    '8,000 pixels wide' => ['wide.png', pngOfSize(8000, 1), 'image/png'],
]);

test('get_file gives only the link for what it cannot show, and says why', function (string $name, ?string $bytes, array $attributes, string $reason) {
    $upload = fileOf($name, $bytes, $attributes);

    $result = askHubTool($this->token, 'get_file', ['id' => $upload->id])->json('result');

    expect($result['isError'])->toBeFalse()
        ->and($result['content'])->toHaveCount(2)
        ->and($result['content'][0]['text'])->toBe("{$name} isn't shown: {$reason}. download_url works for 15 minutes.")
        ->and(array_column($result['content'], 'type'))->toBe(['text', 'text'])
        ->and(json_decode($result['content'][1]['text'], true))->toBe($result['structuredContent'])
        ->and(array_keys($result['structuredContent']))->toBe(['id', 'name', 'mime_type', 'size', 'url', 'download_url']);
})->with([
    'a PDF' => ['a.pdf', '%PDF-1.7', [], "it isn't an image"],
    'a PNG named .txt' => ['a.txt', pngBytes(), [], "it isn't an image"],
    // With no file on the disk: reading it would fail, so its size was checked first.
    'over 5 MB' => ['big.png', null, ['size' => 5 * 1024 * 1024 + 1], "it's over 5 MB"],
    'too wide' => ['wide.png', pngOfSize(8001, 1), [], "it's over 8000 pixels on a side"],
    'too tall' => ['tall.png', pngOfSize(1, 8001), [], "it's over 8000 pixels on a side"],
    'text named .png' => ['a.png', 'just words', [], "it's broken, or isn't the image its name says"],
    'an empty file' => ['a.png', '', [], "it's broken, or isn't the image its name says"],
    'a cut-off PNG' => ['a.png', substr(pngBytes(), 0, 12), [], "it's broken, or isn't the image its name says"],
    'a cut-off JPEG' => ['a.jpg', "\xFF\xD8\xFF\xE0\x00", [], "it's broken, or isn't the image its name says"],
    'a bitmap named .png' => ['a.png', 'BM'.str_repeat("\0", 12).pack('V', 40).pack('VV', 1, 1).pack('vv', 1, 24).str_repeat("\0", 24), [], "it's broken, or isn't the image its name says"],
]);

test('an unknown file and an unfinished one get the same answer', function () {
    $unfinished = Upload::factory()->unfinished()->by(Program::query()->sole())->create();
    Upload::disk()->put($unfinished->path, pngBytes());
    $unknown = '0198c1de-0000-7000-8000-000000000009';
    $answer = fn (string $id): string => "There's no file {$id}. get_issue, list_comments and get_initiative list the files in their text.";

    expect(toolError($this->token, 'get_file', ['id' => $unfinished->id]))->toBe($answer($unfinished->id))
        ->and(toolError($this->token, 'get_file', ['id' => $unknown]))->toBe($answer($unknown));
});

test('a file that storage cannot give is reported, without saying where it is kept', function () {
    Exceptions::fake();
    $upload = fileOf('lost.png', null, ['size' => 10]);

    $message = toolError($this->token, 'get_file', ['id' => $upload->id]);

    expect($message)->toBe("lost.png couldn't be read from storage. Try again, and if it still fails, tell someone who looks after Hub.")
        ->not->toContain($upload->path, 'uploads/', storage_path());
    Exceptions::assertReported(UnableToReadFile::class);
});

test('on R2 the image is read from the bucket, and download_url is a signed URL to it', function () {
    useR2Disk(fn (CommandInterface $command) => Create::promiseFor(new Result(['Body' => Utils::streamFor(pngBytes())])));
    $upload = Upload::factory()->create(['name' => 'shot.png', 'mime_type' => 'image/png', 'size' => strlen(pngBytes())]);

    $result = askHubTool($this->token, 'get_file', ['id' => $upload->id])->json('result');
    $url = json_decode($result['content'][1]['text'], true)['download_url'];
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($result['content'][2]['data'])->toBe(base64_encode(pngBytes()))
        ->and($url)->toStartWith("https://example.r2.cloudflarestorage.com/test-bucket/{$upload->path}?")
        ->and($query)->toHaveKey('X-Amz-Signature')
        ->and((int) $query['X-Amz-Expires'])->toBeBetween(895, 900)
        ->and($query['response-content-type'])->toBe('image/png')
        ->and($query['response-content-disposition'])->toStartWith('inline;');
});

test('on the local disk, download_url gives the bytes with no token, for 15 minutes', function () {
    $root = storage_path('framework/testing/disks/files-by-tool');
    File::deleteDirectory($root);
    config(['filesystems.disks.files.root' => $root]);
    Storage::forgetDisk('files');

    try {
        $bytes = "%PDF-1.7\x00\xff".random_bytes(32);
        $upload = fileOf('a.pdf', $bytes);
        $url = toolData($this->token, 'get_file', ['id' => $upload->id])['download_url'];
        asANewRequest();
        $this->flushHeaders();

        expect($this->get($url)->assertOk()->streamedContent())->toBe($bytes);

        $this->travel(16)->minutes();
        $this->get($url)->assertForbidden();
    } finally {
        File::deleteDirectory($root);
    }
});

test('the url of a file works with the token that asked, for a program and a person connected through OAuth', function (bool $person) {
    $upload = fileOf('a.txt', 'some words');
    Issue::factory()->inProject($this->project)->create(['description' => "[a](/uploads/{$upload->id})"]);
    $token = $person ? connectedTokens(User::factory()->create(), registeredClient())['access_token'] : $this->token;

    $url = toolData($token, 'get_issue', ['id' => 'HUB-1'])['files'][0]['url'];
    asANewRequest();
    $this->flushHeaders()->flushSession();

    expect($this->withToken($token)->get($url)->assertOk()->streamedContent())->toBe('some words');
})->with([
    'a program' => [false],
    'a person' => [true],
]);

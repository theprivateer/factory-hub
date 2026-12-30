<?php

use App\Models\Upload;
use Illuminate\Testing\TestResponse;

/*
 * The local disk's download links. These use the disk as the app set it up, since faking or remaking it would lose how
 * it serves, so they put real files on it and take them off again.
 */

beforeEach(function () {
    $this->token = mcpToken();
    $this->stored = [];
});

afterEach(function () {
    Upload::disk()->delete($this->stored);
});

/**
 * An upload with these bytes on the real local disk.
 *
 * @param  array<string, mixed>  $attributes
 */
function linkedFile(string $name, string $bytes, array $attributes = []): Upload
{
    $extension = substr($name, strrpos($name, '.') + 1);
    $upload = Upload::factory()->create(['name' => $name, 'mime_type' => Upload::TYPES[$extension], 'size' => strlen($bytes), ...$attributes]);
    $upload->forceFill(['path' => "uploads/{$upload->id}.{$extension}"])->save();
    Upload::disk()->put($upload->path, $bytes);
    test()->stored = [...test()->stored, $upload->path];

    return $upload;
}

function downloadUrlOf(Upload $upload): string
{
    return toolData(test()->token, 'get_file', ['id' => $upload->id])['download_url'];
}

/**
 * Fetch a link with no token and nobody signed in.
 */
function follow(string $url): TestResponse
{
    asANewRequest();
    test()->flushHeaders();

    return test()->get($url);
}

test('download_url sends the file with its recorded type and name, and nosniff', function (string $name, string $bytes, string $type, string $disposition, string $policy) {
    $upload = linkedFile($name, $bytes);

    $response = follow(downloadUrlOf($upload))->assertOk();

    expect($response->streamedContent())->toBe($bytes)
        ->and(strtolower((string) $response->headers->get('Content-Type')))->toStartWith($type)
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Disposition'))->toBe($upload->contentDisposition())
        ->toStartWith("{$disposition};")
        ->and($response->headers->get('Content-Security-Policy'))->toBe($policy)
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
})->with([
    'HTML in a text file' => ['notes.txt', '<!DOCTYPE html><script>alert(1)</script>', 'text/plain', 'attachment', "default-src 'none'; sandbox"],
    'a PDF, which has no sandbox' => ['a.pdf', '%PDF-1.7', 'application/pdf', 'inline', "frame-ancestors 'none'"],
    'an image' => ['shot.png', 'bytes', 'image/png', 'inline', "default-src 'none'; sandbox"],
]);

test('a name with quotes and other letters goes with the file', function () {
    $upload = linkedFile('Crème "brûlée" 🎉.txt', 'words');

    $header = (string) follow(downloadUrlOf($upload))->assertOk()->headers->get('Content-Disposition');

    expect($header)->toStartWith('attachment;')
        ->toContain("filename*=utf-8''".rawurlencode('Crème "brûlée" 🎉.txt'))
        ->toMatch('/\A[\x20-\x7E]+\z/');
});

test('a link that is out of date or changed is refused', function () {
    $upload = linkedFile('a.txt', 'first');
    $other = linkedFile('b.txt', 'second');
    $url = downloadUrlOf($upload);

    follow(str_replace($upload->path, $other->path, $url))->assertForbidden();
    follow($url.'0')->assertForbidden();
    follow(str_replace('?', '?upload=1&', $url))->assertForbidden();
    follow(strtok($url, '?'))->assertForbidden();

    $this->travel(16)->minutes();
    follow($url)->assertForbidden();
});

test('a signed link serves only a finished upload', function () {
    $unfinished = linkedFile('a.txt', 'not yet', ['finished_at' => null]);
    $unknown = 'uploads/no-upload-has-this.txt';
    Upload::disk()->put($unknown, 'stray');
    $this->stored = [...$this->stored, $unknown];

    foreach ([$unfinished->path, $unknown] as $path) {
        follow(Upload::disk()->temporaryUrl($path, now()->addMinutes(15)))->assertNotFound();
    }
});

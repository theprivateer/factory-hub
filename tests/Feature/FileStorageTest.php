<?php

use Aws\CommandInterface;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Storage::fake() makes up its own signed URLs, so these tests remake the real local disk, with its folder moved. A
 * remade disk loses the app's serveUsing(), so it serves downloads as the framework does. FileLinkTest covers how Hub
 * serves them.
 */
beforeEach(function () {
    $this->root = storage_path('framework/testing/disks/files-served');

    File::deleteDirectory($this->root);
    config(['filesystems.disks.files.root' => $this->root]);
    Storage::forgetDisk('files');
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

function signedUploadUrl(string $path): string
{
    return Storage::disk('files')->temporaryUploadUrl($path, now()->addMinutes(15))['url'];
}

function signedDownloadUrl(string $path): string
{
    return Storage::disk('files')->temporaryUrl($path, now()->addMinutes(15));
}

/**
 * Every file on the local disk, with what's in it.
 *
 * @return array<string, string>
 */
function storedFiles(): array
{
    $disk = Storage::disk('files');

    return collect($disk->allFiles())->mapWithKeys(fn (string $path): array => [$path => $disk->get($path)])->all();
}

test('files go on the local disk unless FILES_DISK names another', function () {
    expect(config('filesystems.files.disk'))->toBe('files');

    $previous = $_SERVER['FILES_DISK'] ?? null;
    $_SERVER['FILES_DISK'] = 'files_r2';

    try {
        expect((require config_path('filesystems.php'))['files']['disk'])->toBe('files_r2');
    } finally {
        if ($previous === null) {
            unset($_SERVER['FILES_DISK']);
        } else {
            $_SERVER['FILES_DISK'] = $previous;
        }
    }
});

test("the backups' disk is the files' R2 disk with a bucket and token of its own", function () {
    $disks = configFileWith('filesystems.php', [
        'BACKUPS_R2_ACCESS_KEY_ID' => 'backups-key',
        'BACKUPS_R2_SECRET_ACCESS_KEY' => 'backups-secret',
        'BACKUPS_R2_BUCKET' => 'example-hub-backups',
        'R2_ENDPOINT' => 'https://example.r2.cloudflarestorage.com',
    ])['disks'];

    expect($disks['backups_r2'])->toMatchArray([
        'key' => 'backups-key',
        'secret' => 'backups-secret',
        'bucket' => 'example-hub-backups',
        'endpoint' => 'https://example.r2.cloudflarestorage.com',
    ])->and(Arr::except($disks['backups_r2'], ['key', 'secret', 'bucket', 'http']))
        ->toBe(Arr::except($disks['files_r2'], ['key', 'secret', 'bucket', 'http']));
});

test('a request to R2 gives up in time', function (string $disk, int $seconds) {
    $options = [];

    config([
        "filesystems.disks.{$disk}.key" => 'test-key',
        "filesystems.disks.{$disk}.secret" => 'test-secret',
        "filesystems.disks.{$disk}.bucket" => 'test-bucket',
        "filesystems.disks.{$disk}.endpoint" => 'https://example.r2.cloudflarestorage.com',
        "filesystems.disks.{$disk}.handler" => function (CommandInterface $command) use (&$options) {
            $options[] = $command['@http'];

            return Create::promiseFor(new Result);
        },
    ]);
    Storage::forgetDisk($disk);

    Storage::disk($disk)->delete('a.txt');

    expect($options)->toHaveCount(1)
        ->and($options[0])->toMatchArray(['connect_timeout' => 5, 'timeout' => $seconds]);
})->with([
    'the files' => ['files_r2', 15],
    'the backups' => ['backups_r2', 120],
]);

test('a file put to a signed upload URL comes back unchanged from a signed download URL', function () {
    $bytes = "\x00\x01\xff raw bytes\r\n".random_bytes(64);

    $this->call('PUT', signedUploadUrl('notes/there and back.bin'), content: $bytes)->assertNoContent();

    expect(storedFiles())->toBe(['notes/there and back.bin' => $bytes]);

    $response = $this->get(signedDownloadUrl('notes/there and back.bin'))->assertOk();

    expect($response->streamedContent())->toBe($bytes);
});

test('a request with no signature is refused', function () {
    Storage::disk('files')->put('a.txt', 'first');

    $this->get('/files/a.txt')->assertForbidden();
    $this->call('PUT', '/files/a.txt', content: 'changed')->assertForbidden();
    $this->call('PUT', '/files/new.txt?upload=1', content: 'changed')->assertForbidden();

    expect(storedFiles())->toBe(['a.txt' => 'first']);
});

test('a signed URL is refused for any other path', function () {
    Storage::disk('files')->put('a.txt', 'first');
    Storage::disk('files')->put('b.txt', 'second');

    $this->get(str_replace('/a.txt', '/b.txt', signedDownloadUrl('a.txt')))->assertForbidden();
    $this->call('PUT', str_replace('/a.txt', '/b.txt', signedUploadUrl('a.txt')), content: 'changed')->assertForbidden();

    expect(storedFiles())->toBe(['a.txt' => 'first', 'b.txt' => 'second']);
});

test('an expired URL is refused', function () {
    Storage::disk('files')->put('a.txt', 'first');
    $download = signedDownloadUrl('a.txt');
    $upload = signedUploadUrl('a.txt');

    $this->travel(16)->minutes();

    $this->get($download)->assertForbidden();
    $this->call('PUT', $upload, content: 'changed')->assertForbidden();

    // Nor can it be revived by moving its expiry later, as the signature covers that too.
    $later = fn (string $url): string => preg_replace('/expires=\d+/', 'expires='.now()->addHour()->getTimestamp(), $url);

    $this->get($later($download))->assertForbidden();
    $this->call('PUT', $later($upload), content: 'changed')->assertForbidden();

    expect(storedFiles())->toBe(['a.txt' => 'first']);
});

test('a URL only works in the direction it was signed for', function () {
    Storage::disk('files')->put('a.txt', 'first');

    $this->call('PUT', signedDownloadUrl('a.txt'), content: 'changed')->assertForbidden();
    $this->get(signedUploadUrl('a.txt'))->assertForbidden();

    expect(storedFiles())->toBe(['a.txt' => 'first']);
});

test('a signed URL works on another host and port', function () {
    $elsewhere = fn (string $url): string => 'http://elsewhere.example.com:8123'.parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
    $upload = $elsewhere(signedUploadUrl('a.txt'));
    $download = $elsewhere(signedDownloadUrl('a.txt'));

    $this->call('PUT', $upload, content: 'from elsewhere')->assertNoContent();

    expect($this->get($download)->assertOk()->streamedContent())->toBe('from elsewhere');
});

test("the framework's own serving sends an HTML page where it cannot run script", function () {
    $this->call('PUT', signedUploadUrl('page.html'), content: '<!DOCTYPE html><script>alert(1)</script>')->assertNoContent();

    $response = $this->get(signedDownloadUrl('page.html'))->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('text/html')
        ->and($response->headers->get('Content-Security-Policy'))->toContain('sandbox')->not->toContain('allow-scripts');
});

test('the R2 disk signs upload and download URLs for its own bucket, with no network', function () {
    config([
        'filesystems.disks.files_r2.key' => 'test-key',
        'filesystems.disks.files_r2.secret' => 'test-secret',
        'filesystems.disks.files_r2.bucket' => 'test-bucket',
        'filesystems.disks.files_r2.endpoint' => 'https://example.r2.cloudflarestorage.com',
    ]);
    Storage::forgetDisk('files_r2');

    $upload = Storage::disk('files_r2')->temporaryUploadUrl('a.txt', now()->addMinutes(15));
    $download = Storage::disk('files_r2')->temporaryUrl('a.txt', now()->addMinutes(15));

    foreach ([$upload['url'], $download] as $url) {
        expect($url)->toStartWith('https://example.r2.cloudflarestorage.com/test-bucket/a.txt?')
            ->toContain('X-Amz-Signature=')
            ->toContain('%2Fauto%2Fs3%2Faws4_request');
    }

    // So a client needn't work out and send a checksum. Signing alone doesn't show this, so check the settings.
    expect(config('filesystems.disks.files_r2'))->toMatchArray([
        'request_checksum_calculation' => 'when_required',
        'response_checksum_validation' => 'when_required',
    ]);
});

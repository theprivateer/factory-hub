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
 * A PNG's start, which says how big it is, and its end.
 */
function pngOfSize(int $width, int $height): string
{
    $header = 'IHDR'.pack('NN', $width, $height)."\x08\x06\x00\x00\x00";

    return "\x89PNG\r\n\x1a\n".pack('N', 13).$header.pack('N', crc32($header))."\0\0\0\0IEND\xAE\x42\x60\x82";
}

/**
 * Real 16 by 16 pictures, as PHP's GD writes them. The second JPEG is progressive, so it has several scans.
 */
function picture(string $kind): string
{
    return (string) base64_decode(match ($kind) {
        'png' => 'iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAH0lEQVQokWNkYGAQYOAgHrEwCHAwMJCARjWMahg6GgC3uAoWsxrGiQAAAABJRU5ErkJggg==',
        'jpeg' => '/9j/4AAQSkZJRgABAQEAYABgAAD//gA+Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2NjIpLCBkZWZhdWx0IHF1YWxpdHkK/9sAQwAIBgYHBgUIBwcHCQkICgwUDQwLCwwZEhMPFB0aHx4dGhwcICQuJyAiLCMcHCg3KSwwMTQ0NB8nOT04MjwuMzQy/9sAQwEJCQkMCwwYDQ0YMiEcITIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIy/8AAEQgAEAAQAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A8307QOnyV12naB0+T9K6TTtA6fJ+lddp2gdPkopVQyHPttT/2Q==',
        'progressive' => '/9j/4AAQSkZJRgABAQEAYABgAAD//gA+Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2NjIpLCBkZWZhdWx0IHF1YWxpdHkK/9sAQwAIBgYHBgUIBwcHCQkICgwUDQwLCwwZEhMPFB0aHx4dGhwcICQuJyAiLCMcHCg3KSwwMTQ0NB8nOT04MjwuMzQy/9sAQwEJCQkMCwwYDQ0YMiEcITIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIy/8IAEQgAEAAQAwEiAAIRAQMRAf/EABUAAQEAAAAAAAAAAAAAAAAAAAUG/8QAFAEBAAAAAAAAAAAAAAAAAAAAAP/aAAwDAQACEAMQAAABm10lz//EABUQAQEAAAAAAAAAAAAAAAAAAAMA/9oACAEBAAEFAjCMIwjC/8QAFREBAQAAAAAAAAAAAAAAAAAABAD/2gAIAQMBAT8BA+//xAAVEQEBAAAAAAAAAAAAAAAAAAACAP/aAAgBAgEBPwEq/8QAFBABAAAAAAAAAAAAAAAAAAAAIP/aAAgBAQAGPwIf/8QAFRABAQAAAAAAAAAAAAAAAAAAAGH/2gAIAQEAAT8hiiii/9oADAMBAAIAAwAAABAD/8QAFhEAAwAAAAAAAAAAAAAAAAAAACEx/9oACAEDAQE/EIM//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPxB//8QAFhABAQEAAAAAAAAAAAAAAAAAADHB/9oACAEBAAE/EJs8p5Tf/9k=',
        'gif' => 'R0lGODdhEAAQAPcAAAQCBASCRIQCRISChARCJATCZIRCZITCpEQCJESCZMQCZMSCpERCRETChMRChMTCxAQiFASiVIQiVISilARiNATidIRidITitEQiNESidMQidMSitERiVETilMRilMTi1CQCFCSCVKQCVKSClCRCNCTCdKRCdKTCtGQCNGSCdOQCdOSCtGRCVGTClORClOTC1CQiJCSiZKQiZKSipCRiRCTihKRihKTixGQiRGSihOQihOSixGRiZGTipORipOTi5AQSDASSTIQSTISSjARSLATSbIRSbITSrEQSLESSbMQSbMSSrERSTETSjMRSjMTSzAQyHASyXIQyXISynARyPATyfIRyfITyvEQyPESyfMQyfMSyvERyXETynMRynMTy3CQSHCSSXKQSXKSSnCRSPCTSfKRSfKTSvGQSPGSSfOQSfOSSvGRSXGTSnORSnOTS3CQyLCSybKQybKSyrCRyTCTyjKRyjKTyzGQyTGSyjOQyjOSyzGRybGTyrORyrOTy7BQCDBSCTJQCTJSCjBRCLBTCbJRCbJTCrFQCLFSCbNQCbNSCrFRCTFTCjNRCjNTCzBQiHBSiXJQiXJSinBRiPBTifJRifJTivFQiPFSifNQifNSivFRiXFTinNRinNTi3DQCHDSCXLQCXLSCnDRCPDTCfLRCfLTCvHQCPHSCfPQCfPSCvHRCXHTCnPRCnPTC3DQiLDSibLQibLSirDRiTDTijLRijLTizHQiTHSijPQijPSizHRibHTirPRirPTi7BQSFBSSVJQSVJSSlBRSNBTSdJRSdJTStFQSNFSSdNQSdNSStFRSVFTSlNRSlNTS1BQyJBSyZJQyZJSypBRyRBTyhJRyhJTyxFQyRFSyhNQyhNSyxFRyZFTypNRypNTy5DQSJDSSZLQSZLSSpDRSRDTShLRShLTSxHQSRHSShPQShPSSxHRSZHTSpPRSpPTS5DQyNDSydLQydLSytDRyVDTylLRylLTy1HQyVHSylPQylPSy1HRydHTytPRytPTy9CwAAAAAEAAQAAAI/gABAAABChQiFCgECBIkSoECFaqAAAMGDgkSNOjQCRMjRokyZeogQAIDCwMyHLiESJIhToMmNbqgQIEDBwsWPHikSJEjR4sWPXoIECJBigEjFqwMGDJhyoEjF66IECFBhgkDNmwMGDFjwokTF24oUKJBiwMnHrwsWLJhy4MnH76oUKFDgwsXPnysWLBjx4sXP34CUAsRKkEiPqkGDBoxysuiFf6CBAkTJkmSNGmGDBkzZsmSNWsiRIoRK0OmHLmGTJoxbsOmHbuiRIkRJ0uGPHmmTJkzZ8uWHXsKFCpRqkGjFq0OHDpxasujF6+KFClTpkmTFm2OHDhz5smTN28qJVQqU6tDpx69Lly6cevDpx+/qlSpU6dDlz59rly5c+PLlz9/BAQAOw==',
        'webp' => 'UklGRlIAAABXRUJQVlA4IEYAAADQAQCdASoQABAAAUAmJbACdAEOtYmoAAD+/pJTK/q69hsr/m1zEfLZ3olK4NU8uH7Ryd1/vl1//l6Z6r//60/PS2/vgwAA',
    });
}

/**
 * A JPEG with a thumbnail inside it, as a camera writes one: a whole picture, with its own end, in a segment.
 */
function withThumbnail(string $jpeg): string
{
    $thumbnail = "Exif\0\0".picture('jpeg');

    return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($thumbnail) + 2).$thumbnail.substr($jpeg, 2);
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
    'jpeg' => ['a.jpg', picture('jpeg'), 'image/jpeg'],
    'a real PNG' => ['a.png', picture('png'), 'image/png'],
    'a real GIF' => ['a.gif', picture('gif'), 'image/gif'],
    'a real WebP' => ['a.webp', picture('webp'), 'image/webp'],
    'a progressive JPEG' => ['a.jpg', picture('progressive'), 'image/jpeg'],
    'a JPEG with a thumbnail' => ['a.jpg', withThumbnail(picture('jpeg')), 'image/jpeg'],
    'a JPEG with padding before a marker' => ['a.jpg', substr(picture('jpeg'), 0, -2)."\xFF\xFF\xD9", 'image/jpeg'],
    // What phones add after the picture: data of their own, which can look like the start of a scan, or a second picture.
    'a JPEG with data after it' => ['a.jpg', picture('jpeg')."ftypmp42\xFF\xDA\x00\x02\x11\x22", 'image/jpeg'],
    'a JPEG with a second one after it' => ['a.jpg', picture('progressive').picture('jpeg'), 'image/jpeg'],
    'a PNG with bytes after it' => ['a.png', picture('png')."trailing\0\0", 'image/png'],
    'a GIF with bytes after it' => ['a.gif', picture('gif')."trailing\0\0", 'image/gif'],
    'a GIF with other bytes for its trailer' => ['a.gif', substr(picture('gif'), 0, -1)."\0\0", 'image/gif'],
    'a WebP with bytes after it' => ['a.webp', picture('webp').'trailing', 'image/webp'],
    // The padding byte after an odd chunk, counted in the size and left off.
    'a WebP without its padding byte' => ['a.webp', substr(picture('webp'), 0, -1), 'image/webp'],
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
    'half a PNG' => ['a.png', substr(picture('png'), 0, intdiv(strlen(picture('png')), 2)), [], "it's broken, or isn't the image its name says"],
    'half a JPEG' => ['a.jpg', substr(picture('jpeg'), 0, intdiv(strlen(picture('jpeg')), 2)), [], "it's broken, or isn't the image its name says"],
    'a JPEG without its last two bytes' => ['a.jpg', substr(picture('jpeg'), 0, -2), [], "it's broken, or isn't the image its name says"],
    'half a progressive JPEG' => ['a.jpg', substr(picture('progressive'), 0, intdiv(strlen(picture('progressive')), 2)), [], "it's broken, or isn't the image its name says"],
    'a JPEG cut after its thumbnail' => ['a.jpg', substr(withThumbnail(picture('jpeg')), 0, -20), [], "it's broken, or isn't the image its name says"],
    'half a GIF' => ['a.gif', substr(picture('gif'), 0, intdiv(strlen(picture('gif')), 2)), [], "it's broken, or isn't the image its name says"],
    'a GIF without its trailer' => ['a.gif', substr(picture('gif'), 0, -1), [], "it's broken, or isn't the image its name says"],
    'half a WebP' => ['a.webp', substr(picture('webp'), 0, intdiv(strlen(picture('webp')), 2)), [], "it's broken, or isn't the image its name says"],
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

<?php

use App\Actions\Programs\CreateProgramToken;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\Program;
use App\Models\Upload;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('files');
    $this->person = User::factory()->create();
    $this->actingAs($this->person);
});

/**
 * What the browser sends to start uploading a file.
 *
 * @return array{name: string, size: int, sha256: string}
 */
function fileToStart(string $contents = 'some bytes', string $name = 'shot.png'): array
{
    return ['name' => $name, 'size' => strlen($contents), 'sha256' => hash('sha256', $contents)];
}

/**
 * What <x-file-uploads> gives its script, on a page with one.
 *
 * @return array<string, mixed>
 */
function uploaderOptions(string $html): array
{
    $data = issueDocument($html)->querySelector('[x-data^="fileUploads("]')?->getAttribute('x-data') ?? '';

    expect(preg_match("/^fileUploads\(JSON\.parse\('(.*)'\)\)$/s", $data, $matches))->toBe(1);

    return json_decode(json_decode("\"{$matches[1]}\""), associative: true);
}

test('a file is started, sent and finished, and its Markdown comes back', function () {
    // Storage::fake() makes up its own signed URLs, so this uses the real local disk, with its folder moved.
    $root = storage_path('framework/testing/disks/uploads-from-screens');
    File::deleteDirectory($root);
    config(['filesystems.disks.files.root' => $root]);
    Storage::forgetDisk('files');

    try {
        $started = $this->postJson('/uploads', fileToStart())->assertOk();
        $upload = Upload::query()->sole();

        expect($started->getContent())->toContain('"headers":{}')
            ->and($started->json('id'))->toBe($upload->id)
            ->and($started->json('markdown'))->toBeNull()
            ->and($upload->actor->is($this->person))->toBeTrue();

        $this->call('PUT', $started->json('url'), content: 'some bytes')->assertNoContent();

        $this->postJson("/uploads/{$upload->id}/finish")->assertOk()->assertExactJson(['markdown' => $upload->markdown()]);
        expect($upload->fresh()->finished_at)->not->toBeNull()
            ->and(Upload::disk()->get($upload->path))->toBe('some bytes');
    } finally {
        File::deleteDirectory($root);
    }
});

test('a file uploaded before gives its Markdown and nowhere to send it', function () {
    $upload = Upload::factory()->by($this->person)->create(fileToStart());

    $this->postJson('/uploads', fileToStart())->assertOk()->assertExactJson([
        'id' => $upload->id,
        'url' => null,
        'headers' => [],
        'markdown' => $upload->markdown(),
    ]);
});

test("a name's Markdown characters come back escaped", function () {
    Upload::factory()->by($this->person)->create(fileToStart(name: 'a](x) *b*.png'));

    $markdown = $this->postJson('/uploads', fileToStart(name: 'a](x) *b*.png'))->assertOk()->json('markdown');

    expect($markdown)->toStartWith('![a\](x) \*b\*.png](/uploads/');
});

test('neither route works without signing in, and a token is not enough', function (bool $withToken) {
    $upload = Upload::factory()->unfinished()->by($this->person)->create();
    $token = app(CreateProgramToken::class)->handle(Program::factory()->create(), 'Runner');
    auth()->forgetGuards();
    auth()->shouldUse('web');
    auth()->logout();

    if ($withToken) {
        $this->withToken($token);
    }

    $this->postJson('/uploads', fileToStart())->assertUnauthorized()->assertJsonStructure(['message']);
    $this->postJson("/uploads/{$upload->id}/finish")->assertUnauthorized()->assertJsonStructure(['message']);

    expect(Upload::query()->sole()->finished_at)->toBeNull();
})->with(['no token' => false, "a program's token" => true]);

test('what is not a file to upload is refused and saves nothing', function (array $given, array $fields) {
    $this->postJson('/uploads', [...fileToStart(), ...$given])->assertUnprocessable()->assertOnlyJsonValidationErrors($fields);

    expect(Upload::query()->count())->toBe(0);
})->with([
    'nothing given' => [['name' => null, 'size' => null, 'sha256' => null], ['name', 'size', 'sha256']],
    'arrays' => [['name' => ['a.png'], 'size' => [10], 'sha256' => ['a']], ['name', 'size', 'sha256']],
    'a number as a name' => [['name' => 10], ['name']],
    'a number as a hash' => [['sha256' => 10], ['sha256']],
    'a size as text' => [['size' => '10'], ['size']],
    'a decimal size' => [['size' => 10.5], ['size']],
    'a size too big for an integer' => [['size' => 1e30], ['size']],
    'an empty file' => [['size' => 0], ['size']],
    'one byte too many' => [['size' => Upload::MAX_BYTES + 1], ['size']],
    'a kind that is not allowed' => [['name' => 'a.svg'], ['name']],
    'a short hash' => [['sha256' => 'abc'], ['sha256']],
]);

test("a refusal gives the action's own reason", function () {
    $this->postJson('/uploads', fileToStart(name: 'a.svg'))->assertUnprocessable()
        ->assertJsonPath('errors.name.0', fn (string $message): bool => str_starts_with($message, 'A file needs a name ending in one of .png'));
});

test('finishing is refused until the right file has arrived', function (?string $sent) {
    $upload = Upload::factory()->unfinished()->by($this->person)->create(fileToStart());

    if ($sent !== null) {
        Upload::disk()->put($upload->putPath(), $sent);
    }

    $this->postJson("/uploads/{$upload->id}/finish")->assertUnprocessable()->assertOnlyJsonValidationErrors('upload');

    expect($upload->fresh()->finished_at)->toBeNull();
})->with(['nothing sent' => null, 'other contents' => 'other text']);

test("someone else's upload and one that does not exist are refused alike", function () {
    $theirs = Upload::factory()->unfinished()->by(User::factory()->create())->create(fileToStart());
    Upload::disk()->put($theirs->putPath(), 'some bytes');

    $refused = $this->postJson("/uploads/{$theirs->id}/finish")->assertUnprocessable()->json();

    $this->postJson('/uploads/'.Str::uuid7().'/finish')->assertUnprocessable()->assertExactJson($refused);
    $this->postJson('/uploads/not-an-id/finish')->assertNotFound();
    expect($theirs->fresh()->finished_at)->toBeNull();
});

test("on R2 the browser is given only the headers the bucket's CORS has to allow", function () {
    useR2Disk();

    $headers = $this->postJson('/uploads', fileToStart())->assertOk()->json('headers');

    expect(array_change_key_case($headers))->toEqual([
        'content-type' => 'image/png',
        'x-amz-checksum-sha256' => base64_encode(hash('sha256', 'some bytes', true)),
    ]);
});

test('every box for writing Markdown can have files attached', function (string $component, Closure $parameters, string $box) {
    $html = Livewire::test($component, $parameters())->html();
    $page = issueDocument($html);
    $options = uploaderOptions($html);

    expect($page->querySelectorAll('[x-data^="fileUploads("]'))->toHaveCount(1)
        ->and($options['target'])->toBe($box)
        ->and($page->querySelector("textarea[id='{$box}']"))->not->toBeNull()
        ->and($options['urls'])->toBe(['start' => '/uploads', 'finish' => '/uploads/__id__/finish'])
        ->and($options['maxBytes'])->toBe(Upload::MAX_BYTES)
        ->and(shownTexts($html, '[x-data^="fileUploads("] button[x-on\:click="choose()"]'))->toBe(['Attach files']);

    $accepted = explode(',', $page->querySelector('input[type="file"][multiple]')->getAttribute('accept'));
    expect($accepted)->toBe(array_map(fn (string $extension): string => ".{$extension}", array_keys(Upload::TYPES)));
})->with([
    'a description' => ['description-editor', fn (): array => ['issue' => Issue::factory()->create()], 'description-text'],
    'a comment' => ['issue-comments', fn (): array => ['issue' => Issue::factory()->create()], 'comment-body'],
    'a new issue' => ['pages::new-issue', fn (): array => [], 'issue-description'],
    'an initiative' => ['initiative-editor', fn (): array => ['initiative' => Initiative::factory()->create()], 'initiative-description'],
    'a new initiative' => ['pages::new-initiative', fn (): array => [], 'initiative-description'],
]);

/**
 * Saving waits for a file to upload unless its action is named here, so none of these may save the text.
 */
test('only what leaves the text unsaved can be done while a file uploads', function () {
    $editor = Livewire::test('description-editor', ['issue' => Issue::factory()->create()])->html();
    $comments = Livewire::test('issue-comments', ['issue' => Issue::factory()->create()])->html();

    expect(uploaderOptions($editor)['free'])->toBe(['write', 'preview', 'discard', '$refresh'])
        ->and(uploaderOptions($comments)['free'])->toBe(['gotoPage', 'previousPage', 'nextPage'])
        ->and(uploaderOptions(Livewire::test('pages::new-issue')->html())['free'])->toContain('setProject')->not->toContain('create')
        ->and(uploaderOptions(Livewire::test('pages::new-initiative')->html())['free'])->toContain('setProject')->not->toContain('create');
});

test('a preview shows a file that is still uploading by name, and has no button to attach another', function () {
    $page = Livewire::test('description-editor', ['issue' => Issue::factory()->create()])
        ->set('text', 'Before [Uploading shot.png…](uploading:k3f9a2) after')
        ->call('preview');

    expect(shownTexts($page, '.markdown'))->toBe(['Before Uploading shot.png… after'])
        ->and(issueDocument($page)->querySelector('button[x-on\:click="choose()"]')->parentElement->getAttribute('class'))->toBe('hidden');
});

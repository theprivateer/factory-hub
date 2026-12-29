<?php

use App\Actions\Markdown\RenderMarkdown;
use App\Actions\Programs\CreateProgramToken;
use App\Actions\Programs\RevokeProgramToken;
use App\Models\Issue;
use App\Models\Program;
use App\Models\Project;
use App\Models\Upload;
use App\Models\User;
use App\Notifications\SignInLink;
use Dom\Element;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\PersonalAccessTokenFactory;
use Laravel\Passport\Token;

beforeEach(function () {
    Storage::fake('files');
});

/**
 * A finished upload with its file on the disk.
 *
 * @param  array<string, mixed>  $attributes
 */
function storedUpload(array $attributes = [], string $bytes = 'some bytes'): Upload
{
    $upload = Upload::factory()->create($attributes);
    Upload::disk()->put($upload->path, $bytes);

    return $upload;
}

/**
 * What an upload of this kind is recorded with.
 *
 * @return array<string, string>
 */
function uploadKind(string $extension, string $name = 'file'): array
{
    return ['name' => "{$name}.{$extension}", 'mime_type' => Upload::TYPES[$extension]];
}

/**
 * Fetches a file as a fresh request would, with nobody signed in unless there's a token.
 *
 * @param  array<string, string>  $headers
 */
function fetchUpload(Upload|string $upload, ?string $token = null, array $headers = ['Accept' => '*/*']): TestResponse
{
    auth()->forgetGuards();
    auth()->shouldUse('web');
    test()->flushHeaders();

    if ($token !== null) {
        test()->withToken($token);
    }

    return test()->get('/uploads/'.($upload instanceof Upload ? $upload->id : $upload), $headers);
}

/**
 * A new program's token.
 */
function programToken(?Program $program = null): string
{
    return app(CreateProgramToken::class)->handle($program ?? Program::factory()->create(), 'Runner');
}

/**
 * A new token for a person.
 */
function personToken(User $person): string
{
    app(ClientRepository::class)->createPersonalAccessGrantClient('Hub people', 'users');

    return $person->createToken('Laptop')->accessToken;
}

/**
 * The name a Content-Disposition header gives a client that reads `filename*`.
 */
function dispositionName(string $header): string
{
    if (preg_match('/filename\*=utf-8\'\'([^;]+)/i', $header, $matches) === 1) {
        return rawurldecode($matches[1]);
    }

    preg_match('/filename=("(?:[^"\\\\]|\\\\.)*"|[^;]+)/', $header, $matches);

    return str_starts_with($matches[1], '"') ? stripslashes(substr($matches[1], 1, -1)) : $matches[1];
}

test('anyone signed in, and anyone with a token, gets the file exactly as it was sent', function () {
    $bytes = "\x00\x01\xff raw bytes\r\n".random_bytes(64);
    $uploader = User::factory()->create();
    $upload = storedUpload(['actor_type' => 'user', 'actor_id' => $uploader->id], $bytes);

    foreach ([$uploader, User::factory()->create()] as $person) {
        auth()->forgetGuards();

        expect($this->actingAs($person)->get("/uploads/{$upload->id}")->assertOk()->streamedContent())->toBe($bytes);
    }

    auth()->guard('web')->logout();

    expect(fetchUpload($upload, programToken())->assertOk()->streamedContent())->toBe($bytes)
        ->and(fetchUpload($upload, personToken(User::factory()->create()))->assertOk()->streamedContent())->toBe($bytes);
});

test('fetching a file with a token records its use', function () {
    $upload = storedUpload();
    $program = programToken();
    $person = personToken(User::factory()->create());

    expect(Token::query()->whereNotNull('last_used_at')->count())->toBe(0);

    $this->travelTo(Carbon::parse('2026-12-29 10:00:00'));

    foreach ([$program, $person] as $token) {
        fetchUpload($upload, $token)->assertOk();
    }

    // As stored, since Carbon reads a missing time as now.
    expect(Token::query()->toBase()->pluck('last_used_at')->all())
        ->toBe(['2026-12-29 10:00:00', '2026-12-29 10:00:00']);
});

test('a browser that is signed out is sent to sign in, and then back to the file', function () {
    $upload = storedUpload();

    fetchUpload($upload, headers: ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8'])
        ->assertRedirect('/login')
        ->assertSessionHas('url.intended', url("/uploads/{$upload->id}"));
});

test('signing in with the emailed link leads to the file that was opened while signed out', function () {
    Notification::fake();
    $person = User::factory()->create(['email' => 'rae@example.com']);
    $upload = storedUpload();
    $browser = ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8'];

    $this->get("/uploads/{$upload->id}", $browser)->assertRedirect('/login');
    $this->get('/login', $browser)->assertOk();
    $this->post('/login', ['email' => 'rae@example.com'], $browser)->assertRedirect('/login');

    $link = Notification::sent($person, SignInLink::class)->sole()->url;

    $this->get($link, $browser)->assertRedirect(url("/uploads/{$upload->id}"));

    // So that only what the browser was left with signs them in.
    auth()->forgetGuards();

    expect($this->get("/uploads/{$upload->id}", $browser)->assertOk()->streamedContent())->toBe('some bytes');
    $this->assertAuthenticatedAs($person);
});

test('anything else that is signed out gets a 401, and leaves no address to go to after signing in', function (?string $accept, ?string $token) {
    $upload = storedUpload();

    fetchUpload($upload, $token, $accept === null ? [] : ['Accept' => $accept])
        ->assertUnauthorized()
        ->assertHeaderMissing('Location')
        ->assertSessionMissing('url.intended');
})->with([
    'an image on a page' => ['image/avif,image/webp,image/*,*/*;q=0.8', null],
    'curl' => ['*/*', null],
    'an empty Accept' => ['', null],
    'curl with a made-up token' => ['*/*', 'not-a-real-token'],
    'a program asking for JSON' => ['application/json', 'not-a-real-token'],
]);

test('a revoked token gets a 401', function () {
    $upload = storedUpload();
    $program = Program::factory()->create();
    $token = programToken($program);

    fetchUpload($upload, $token)->assertOk();

    app(RevokeProgramToken::class)->handle($program, 'Runner');

    fetchUpload($upload, $token)->assertUnauthorized()->assertSessionMissing('url.intended');
});

test('a token from a client with no provider is never taken as a program', function () {
    $program = Program::factory()->create();
    $upload = storedUpload(['actor_type' => 'program', 'actor_id' => $program->id]);
    app(ClientRepository::class)->createPersonalAccessGrantClient('No provider', null);
    $token = app(PersonalAccessTokenFactory::class)->make($program->id, 'Orphan', ['*'], 'users')->accessToken;

    expect(User::find($program->id))->toBeNull()
        ->and(Token::query()->where('name', 'Orphan')->sole()->client->provider)->toBeNull();

    fetchUpload($upload, $token)->assertUnauthorized();
});

test('the rule that answers signed-out requests with a 401 is for files alone', function () {
    $this->get('/triage', ['Accept' => '*/*'])->assertRedirect('/login');
    $this->get('/issues/HUB-1', ['Accept' => 'image/*'])->assertRedirect('/login');
});

test('an unknown upload and an unfinished one give the same 404, even to whoever started it', function () {
    $uploader = User::factory()->create();
    $unfinished = Upload::factory()->unfinished()->by($uploader)->create();
    Upload::disk()->put($unfinished->path, 'some bytes');
    $this->actingAs($uploader);

    $first = $this->get("/uploads/{$unfinished->id}", ['Accept' => 'application/json'])->assertNotFound();
    $second = $this->get('/uploads/'.fake()->uuid(), ['Accept' => 'application/json'])->assertNotFound();

    expect($first->json('message'))->toBe($second->json('message'));
});

test('signed out, an unknown upload and an unfinished one look like any other', function () {
    $unfinished = Upload::factory()->unfinished()->create();

    foreach ([$unfinished->id, fake()->uuid()] as $id) {
        fetchUpload($id)->assertUnauthorized();
        fetchUpload($id, headers: ['Accept' => 'text/html'])->assertRedirect('/login');
    }
});

test('an address that is not a UUID is a 404', function (string $id) {
    $this->actingAs(User::factory()->create())->get("/uploads/{$id}")->assertNotFound();
})->with(['1', 'shot.png', '00000000-0000-0000-0000-00000000000', 'zzzzzzzz-zzzz-zzzz-zzzz-zzzzzzzzzzzz']);

test('a finished upload whose file has gone is a 404', function () {
    $upload = Upload::factory()->create();

    $this->actingAs(User::factory()->create())->get("/uploads/{$upload->id}")->assertNotFound();
});

test('each kind of file is sent with its recorded type, and cannot run as a page of Hub', function (string $extension) {
    $upload = storedUpload(uploadKind($extension));
    $type = Upload::TYPES[$extension];

    $response = $this->actingAs(User::factory()->create())->get("/uploads/{$upload->id}")->assertOk();

    // Symfony adds a character set to text types.
    expect(strtolower((string) $response->headers->get('Content-Type')))
        ->toBe(str_starts_with($type, 'text/') ? "{$type}; charset=utf-8" : $type)
        ->and((string) $response->headers->get('Content-Disposition'))
        ->toStartWith(str_starts_with($type, 'image/') || $extension === 'pdf' ? 'inline;' : 'attachment;')
        ->toContain("file.{$extension}")
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('private'))->toBeTrue()
        ->and($response->headers->get('Content-Security-Policy'))
        ->toBe($extension === 'pdf' ? null : "default-src 'none'; sandbox")
        ->and($response->headers->get('Content-Length'))->toBe('10');
})->with(array_keys(Upload::TYPES));

test('the recorded type is sent whatever the file holds', function () {
    $html = '<!DOCTYPE html><script>alert(1)</script>';
    $upload = storedUpload(uploadKind('png'), $html);

    $response = $this->actingAs(User::factory()->create())->get("/uploads/{$upload->id}")->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('image/png')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->streamedContent())->toBe($html);
});

test('HEAD and range requests are answered with the same headers', function () {
    $upload = storedUpload(uploadKind('txt'));
    $this->actingAs(User::factory()->create());

    $responses = [
        $this->call('HEAD', "/uploads/{$upload->id}")->assertOk(),
        $this->get("/uploads/{$upload->id}", ['Range' => 'bytes=0-3'])->assertOk(),
    ];

    foreach ($responses as $response) {
        expect(strtolower((string) $response->headers->get('Content-Type')))->toBe('text/plain; charset=utf-8')
            ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment;')
            ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
            ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
            ->and($response->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; sandbox");
    }
});

test('HEAD is refused when signed out', function () {
    $upload = storedUpload();

    $this->call('HEAD', "/uploads/{$upload->id}", server: ['HTTP_ACCEPT' => '*/*'])->assertUnauthorized();
});

test('on R2 the file is fetched by a short-lived signed URL, which carries its type and name', function (string $extension, string $disposition) {
    useR2Disk();
    $upload = Upload::factory()->create(uploadKind($extension, 'My file ½'));

    $response = $this->actingAs(User::factory()->create())->get("/uploads/{$upload->id}")->assertFound();

    $location = (string) $response->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($location)->toStartWith("https://example.r2.cloudflarestorage.com/test-bucket/{$upload->path}?")
        // A few seconds short is fine: the signer reads the real clock, which can tick over after the expiry is worked out.
        ->and((int) $query['X-Amz-Expires'])->toBeBetween(895, 900)
        ->and($query)->toHaveKey('X-Amz-Signature')
        ->and($query['response-content-type'])->toBe(Upload::TYPES[$extension])
        ->and($query['response-content-disposition'])->toStartWith("{$disposition};")
        ->and(dispositionName($query['response-content-disposition']))->toBe("My file ½.{$extension}")
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('private'))->toBeTrue();
})->with([['png', 'inline'], ['pdf', 'inline'], ['csv', 'attachment']]);

test('on R2 an unfinished upload is a 404, and someone signed out gets no URL', function () {
    useR2Disk();
    $unfinished = Upload::factory()->unfinished()->create();
    $finished = Upload::factory()->create();

    fetchUpload($finished)->assertUnauthorized()->assertHeaderMissing('Location');

    $this->actingAs(User::factory()->create())->get("/uploads/{$unfinished->id}")
        ->assertNotFound()
        ->assertHeaderMissing('Location');
});

test('any name an upload can have goes in the header', function (string $name) {
    $upload = storedUpload(['name' => $name, 'mime_type' => 'image/png']);

    $response = $this->actingAs(User::factory()->create())->get("/uploads/{$upload->id}")->assertOk();
    $header = (string) $response->headers->get('Content-Disposition');

    expect(dispositionName($header))->toBe($name)
        ->and($header)->toMatch('/\A[\x20-\x7E]+\z/');
})->with([
    'quotes' => 'a "quoted" \'name\'.png',
    'percent' => '100% %41 sure.png',
    'a half' => '½.png',
    'accents' => 'Crème brûlée.png',
    'emoji' => '🎉 party 👨‍👩‍👧.png',
    'semicolon' => 'a; filename=b.png',
    'letters no ASCII has' => '写真.png',
    '255 characters' => str_repeat('a', 251).'.png',
    '255 emoji' => str_repeat('🎉', 251).'.png',
]);

test('an image goes into Markdown as an image, and anything else as a link', function (string $extension) {
    $upload = Upload::factory()->create(uploadKind($extension));
    $bang = str_starts_with(Upload::TYPES[$extension], 'image/') ? '!' : '';

    expect($upload->markdown())->toBe("{$bang}[file.{$extension}](/uploads/{$upload->id})");
})->with(array_keys(Upload::TYPES));

test('a name comes out of the Markdown as it is, in one image or link', function (string $name) {
    Issue::factory()->inProject(Project::factory()->create(['key' => 'HUB']))->create();
    $upload = Upload::factory()->create(['name' => $name, 'mime_type' => Upload::TYPES[substr($name, strrpos($name, '.') + 1)]]);
    $markdown = $upload->markdown();

    foreach ([$markdown, "| File |\n| --- |\n| {$markdown} |"] as $text) {
        $page = issueDocument((string) app(RenderMarkdown::class)->handle($text));
        $found = iterator_to_array($page->querySelectorAll('a, img'), false);

        expect($found)->toHaveCount(1);

        /** @var Element $element */
        $element = $found[0];
        $isImage = $upload->isImage();

        expect($element->localName)->toBe($isImage ? 'img' : 'a')
            ->and($element->getAttribute($isImage ? 'src' : 'href'))->toBe("/uploads/{$upload->id}")
            ->and($isImage ? $element->getAttribute('alt') : $element->textContent)->toBe($name)
            ->and($element->childElementCount)->toBe(0);
    }
})->with([
    'brackets' => 'a]b[.png',
    'a link in a name' => '[a](b).pdf',
    'emphasis' => '*a*_b_.png',
    'emphasis in a link' => '*a*_b_.pdf',
    'backticks' => '`a` ``b.pdf',
    'a tag' => '<b>.png',
    'a tag in a link' => '<b>.pdf',
    'an entity' => '&amp;.png',
    'an entity in a link' => '&amp;.pdf',
    'a pipe' => 'a|b.pdf',
    'a pipe in an image' => 'a|b.png',
    'strikethrough' => '~~a~~.pdf',
    // After a space, where a bare address would otherwise become a link.
    'a web address' => 'see www.a_b.example.com.png',
    'a web address in a link' => 'see www.a_b.example.com.pdf',
    'an email address' => 'me@example.com.pdf',
    'an issue id' => 'HUB-1.png',
    'an issue id in a link' => 'HUB-1 notes.pdf',
    'other punctuation' => '!#$()+,-.:;=?@^{}\'".pdf',
]);

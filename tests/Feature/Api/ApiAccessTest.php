<?php

use App\Actions\Programs\CreateProgramToken;
use App\Actions\Programs\RevokeProgramToken;
use App\Models\Issue;
use App\Models\Program;
use App\Models\Upload;
use App\Models\User;
use Carbon\CarbonInterval;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as ApiRoute;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;

beforeEach(function () {
    $this->program = Program::factory()->create(['name' => 'Factory']);
    $this->token = app(CreateProgramToken::class)->handle($this->program, 'Runner');
});

/**
 * A route's address after /api/v1/, with an id where it takes one.
 */
function apiAddress(ApiRoute $route): string
{
    return str_replace(['api/v1/', '{id}'], ['', '0199a1b2-0000-7000-8000-000000000000'], $route->uri());
}

function personalClient(): void
{
    app(ClientRepository::class)->createPersonalAccessGrantClient('Hub people', 'users');
}

test('every route is under /api/v1/, for programs only and limited', function () {
    expect(apiRoutes())->toHaveCount(6);

    foreach (apiRoutes() as $route) {
        expect($route->uri())->toStartWith('api/v1/')
            ->and($route->gatherMiddleware())->toContain('program-auth', 'throttle:api');
    }
});

test('every route refuses anyone without a program token, in JSON', function (Closure $sends, array $headers) {
    $token = $sends->call($this);

    foreach (apiRoutes() as $route) {
        $response = askApi($token, $route->methods()[0], apiAddress($route), headers: $headers);

        expect($response->status())->toBe(401, $route->uri());
        $response->assertHeader('Content-Type', 'application/json')->assertExactJson(['message' => 'Unauthenticated.']);
    }

    expect(Issue::query()->count())->toBe(0)
        ->and(Upload::query()->count())->toBe(0);
})->with([
    'no token' => [fn (): ?string => null],
    'a made-up one' => [fn (): string => 'not-a-real-token'],
    'a revoked one' => [function (): string {
        app(RevokeProgramToken::class)->handle($this->program, 'Runner');

        return $this->token;
    }],
    "a removed program's" => [function (): string {
        $this->program->delete();

        return $this->token;
    }],
    'one out of date' => [function (): string {
        Passport::personalAccessTokensExpireIn(CarbonInterval::minutes(-1));

        return app(CreateProgramToken::class)->handle($this->program, 'Old runner');
    }],
    "a person's own" => [function (): string {
        personalClient();

        return User::factory()->admin()->create()->createToken('Laptop', ['mcp:use'])->accessToken;
    }],
    "a person's own with every scope" => [function (): string {
        personalClient();

        return User::factory()->admin()->create()->createToken('Laptop', ['*'])->accessToken;
    }],
    "a person's, who has gone and had a program's id" => [function (): string {
        personalClient();
        $person = User::factory()->create(['id' => $this->program->id]);
        $token = $person->createToken('Laptop', ['mcp:use'])->accessToken;
        $person->delete();

        return $token;
    }],
    "an app's OAuth token" => [fn (): string => connectedTokens(User::factory()->admin()->create(), registeredClient())['access_token']],
])->with([
    'asking for JSON' => [[]],
    'asking for a page' => [['Accept' => 'text/html']],
]);

test('being signed in to the website is not enough', function () {
    $person = User::factory()->admin()->create();

    foreach (apiRoutes() as $route) {
        asANewRequest();

        $this->actingAs($person, 'web')->json($route->methods()[0], '/'.str_replace('{id}', 'x', $route->uri()))
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }
});

test("a program's token works and its use is recorded, whoever has the same id", function () {
    $this->travelTo('2026-12-30 09:00:00');
    User::factory()->create(['id' => $this->program->id]);

    askApi($this->token, 'GET', 'projects')->assertOk();

    expect(Token::query()->sole()->getAttribute('last_used_at'))->toBe('2026-12-30 09:00:00');
});

test('no route has a session, cookies or a CSRF token', function () {
    foreach (apiRoutes() as $route) {
        $middleware = app(Router::class)->gatherRouteMiddleware($route);

        expect($middleware)
            ->not->toContain(StartSession::class)
            ->not->toContain(PreventRequestForgery::class)
            ->not->toContain(EncryptCookies::class);

        $response = askApi($this->token, $route->methods()[0], apiAddress($route));

        expect($response->status())->toBeIn([200, 422])
            ->and($response->headers->getCookies())->toBe([]);
    }
});

test('each program has 300 calls a minute, counted apart from /mcp', function () {
    $other = mcpToken(Program::factory()->create());

    foreach (range(1, 300) as $call) {
        askApi($this->token, 'GET', 'labels')->assertOk();
    }

    askApi($this->token, 'GET', 'labels')->assertTooManyRequests()
        ->assertHeader('Content-Type', 'application/json')
        ->assertHeader('Retry-After');
    askHub($this->token, 'ping')->assertOk();
    askApi($other, 'GET', 'labels')->assertOk();

    $this->travel(61)->seconds();
    askApi($this->token, 'GET', 'labels')->assertOk();
});

test('an unknown route and a wrong method are refused in JSON', function (string $method, string $address, int $status) {
    askApi($this->token, $method, $address, headers: ['Accept' => 'text/html'])
        ->assertStatus($status)
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonStructure(['message']);
})->with([
    'no such route' => ['GET', 'nothing', 404],
    'no such version' => ['GET', '../v2/projects', 404],
    'a wrong method' => ['DELETE', 'issues', 405],
    'another' => ['GET', 'uploads', 405],
]);

// Only the length is claimed, so no big body is sent.
test('a body longer than PHP takes is refused in JSON', function () {
    asANewRequest();

    $this->call('POST', '/api/v1/issues', server: [
        'HTTP_AUTHORIZATION' => "Bearer {$this->token}", 'HTTP_ACCEPT' => 'text/html', 'CONTENT_LENGTH' => (string) PHP_INT_MAX,
    ])
        ->assertStatus(413)
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonStructure(['message']);
})->skip(fn (): bool => ini_parse_quantity((string) ini_get('post_max_size')) === 0, 'PHP has no limit here.');

test("an error of Hub's own says nothing about itself", function () {
    config(['app.debug' => false]);
    Schema::table('projects', fn (Blueprint $table) => $table->renameColumn('name', 'renamed'));

    askApi($this->token, 'GET', 'projects', headers: ['Accept' => 'text/html'])
        ->assertInternalServerError()
        ->assertExactJson(['message' => 'Server Error']);
});

test('only the API reads arguments as they are sent', function () {
    Route::post('/test-trimmed', fn (Request $request): array => $request->all());

    $this->postJson('/test-trimmed', ['name' => '  Kettle  ', 'note' => ''])
        ->assertExactJson(['name' => 'Kettle', 'note' => null]);
});

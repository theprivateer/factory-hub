<?php

use App\Actions\GitHub\GitHubApp;
use App\Actions\GitHub\GitHubReadFailed;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->travelTo('2026-01-15 10:00:00');
    Sleep::fake();
    useGitHubApp();
});

/**
 * Why something couldn't be read, after checking that it tells nothing it shouldn't.
 */
function gitHubFailure(Closure $attempt): GitHubReadFailed
{
    try {
        $attempt();
    } catch (GitHubReadFailed $failure) {
        $secrets = [GITHUB_TEST_TOKEN, config('services.github.app_private_key'), substr(gitHubTestKey(), 40, 30), 'eyJ', 'Stop the kettle', 'The lid'];

        expect($failure->getPrevious())->toBeNull()
            ->and(array_filter($secrets, fn (?string $secret): bool => filled($secret) && str_contains((string) $failure, $secret)))->toBe([]);

        return $failure;
    }

    throw new RuntimeException('It should have failed.');
}

/**
 * @return array<string, mixed> what a part of a JSON Web Token says
 */
function jwtPart(string $part): array
{
    return json_decode(base64_decode(strtr($part, '-_', '+/')), true);
}

test('it signs in as the app, then reads with the token of its one installation', function () {
    fakeGitHub(fn (string $path): ?array => $path === 'example/demo/pulls/7' ? pullRequestAnswer() : null);
    $gitHub = app(GitHubApp::class);

    expect($gitHub->accountId())->toBe(3004)
        ->and($gitHub->pullRequest('example/demo', 7)['title'])->toBe('Stop the kettle leaking');

    $requests = Http::recorded()->map(fn (array $pair): Request => $pair[0])->values();
    expect($requests->map(fn (Request $request): string => $request->method().' '.$request->url())->all())->toBe([
        'GET https://api.github.com/app/installations',
        'POST https://api.github.com/app/installations/5005/access_tokens',
        'GET https://api.github.com/repos/example/demo/pulls/7',
    ]);

    foreach ($requests as $request) {
        expect($request->header('Accept'))->toBe(['application/vnd.github+json'])
            ->and($request->header('X-GitHub-Api-Version'))->toBe(['2026-03-10'])
            ->and($request->header('User-Agent'))->toBe(['Hub']);
    }

    expect($requests[1]->body())->toBe('{}')
        ->and($requests[2]->header('Authorization'))->toBe(['Bearer '.GITHUB_TEST_TOKEN]);
});

test('the JSON Web Token is signed with the private key and lasts less than 10 minutes', function () {
    fakeGitHub(fn () => null);

    app(GitHubApp::class)->accountId();

    $jwt = Str::after(Http::recorded()[0][0]->header('Authorization')[0], 'Bearer ');
    [$header, $claims, $signature] = explode('.', $jwt);
    $publicKey = openssl_pkey_get_details(openssl_pkey_get_private(gitHubTestKey()))['key'];

    expect(openssl_verify("{$header}.{$claims}", base64_decode(strtr($signature, '-_', '+/')), $publicKey, OPENSSL_ALGO_SHA256))->toBe(1)
        ->and(jwtPart($header))->toBe(['alg' => 'RS256', 'typ' => 'JWT'])
        ->and(jwtPart($claims))->toBe(['iat' => now()->timestamp - 60, 'exp' => now()->timestamp + 540, 'iss' => GITHUB_TEST_CLIENT_ID])
        ->and($jwt)->not->toContain('=');
});

test('a token of any length is used', function (int $length) {
    $token = str_repeat('a.B-9_', $length);
    fakeGitHub(fn (): array => pullRequestAnswer(), ['token' => fn () => Http::response(['token' => $token, 'expires_at' => '2026-01-15T11:00:00Z'], 201)]);

    app(GitHubApp::class)->pullRequest('example/demo', 7);

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', "Bearer {$token}"));
})->with([1, 200]);

test('a new token is made once the old one has 5 minutes left', function (int $minutes, int $tokens) {
    $made = 0;
    fakeGitHub(fn (): array => pullRequestAnswer(), ['token' => function () use (&$made) {
        $made++;

        return Http::response(['token' => "token-{$made}", 'expires_at' => now()->addHour()->toIso8601ZuluString()], 201);
    }]);
    $gitHub = app(GitHubApp::class);

    $gitHub->pullRequest('example/demo', 7);
    $this->travel($minutes)->minutes();
    $gitHub->pullRequest('example/demo', 8);

    expect($made)->toBe($tokens);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/8') && $request->hasHeader('Authorization', "Bearer token-{$tokens}"));
})->with(['before' => [54, 1], 'after' => [55, 2]]);

test('it stops when it cannot sign in', function (array $signIn, string $reason) {
    fakeGitHub(fn () => null, $signIn);

    $failure = gitHubFailure(function (): void {
        $gitHub = app(GitHubApp::class);
        $gitHub->accountId();
        $gitHub->pullRequest('example/demo', 7);
    });

    expect($failure->getMessage())->toBe($reason)
        ->and($failure->stops)->toBeTrue();
})->with([
    'no installation' => [['installations' => fn () => Http::response([])], "The GitHub App isn't installed on any account."],
    'two' => [['installations' => fn () => Http::response([['id' => 1], ['id' => 2]])], 'The GitHub App is installed on more than one account, and Hub reads only one.'],
    'no account id' => [['installations' => fn () => Http::response([['id' => 5005, 'account' => null]])], "GitHub's answer to signing in couldn't be read."],
    'not JSON' => [['installations' => fn () => Http::response('eyJ')], "GitHub's answer to signing in couldn't be read."],
    'a wrong key' => [['installations' => fn () => Http::response(['message' => 'eyJ'], 401)], "GitHub wouldn't sign Hub in (401). Check the app's client ID, its private key and where it's installed."],
    'GitHub is down' => [['installations' => fn () => Http::response('eyJ', 503)], 'GitHub is having trouble (503).'],
    'no connection' => [['installations' => fn (Request $request) => Http::failedConnection()($request)], "GitHub couldn't be reached."],
    'a limit' => [['token' => fn () => Http::response('eyJ', 429, ['retry-after' => '90'])], "GitHub's limit is reached (429). Try again after 2026-01-15 10:01:30 UTC."],
    'the token refused' => [['token' => fn () => Http::response('eyJ', 404)], "GitHub wouldn't sign Hub in (404). Check the app's client ID, its private key and where it's installed."],
    'no token' => [['token' => fn () => Http::response(['expires_at' => '2026-01-15T11:00:00Z'], 201)], "GitHub's answer to signing in couldn't be read."],
    'a token that cannot go in a header' => [['token' => fn () => Http::response(['token' => GITHUB_TEST_TOKEN."\n", 'expires_at' => '2026-01-15T11:00:00Z'], 201)], "GitHub's answer to signing in couldn't be read."],
    'no time' => [['token' => fn () => Http::response(['token' => GITHUB_TEST_TOKEN, 'expires_at' => 'eyJ'], 201)], "GitHub's answer to signing in couldn't be read."],
]);

test('a setting that is missing is named, and nothing is asked of GitHub', function (array $config, string $names) {
    config($config);

    $failure = gitHubFailure(fn () => app(GitHubApp::class)->ensureSettings());

    expect($failure->getMessage())->toBe("Set {$names} first (docs/github-app.md, step 4).")
        ->and($failure->stops)->toBeTrue();
})->with([
    'both' => [['services.github.app_client_id' => null, 'services.github.app_private_key' => null], 'GITHUB_APP_CLIENT_ID and GITHUB_APP_PRIVATE_KEY'],
    'the client ID' => [['services.github.app_client_id' => ''], 'GITHUB_APP_CLIENT_ID'],
    'the key' => [['services.github.app_private_key' => ''], 'GITHUB_APP_PRIVATE_KEY'],
]);

test('a key that cannot be read is refused', function (Closure $key) {
    config(['services.github.app_private_key' => $key()]);

    $failure = gitHubFailure(fn () => app(GitHubApp::class)->ensureSettings());

    expect($failure->getMessage())->toBe("GITHUB_APP_PRIVATE_KEY isn't an RSA private key in base64 (docs/github-app.md, step 4).")
        ->and($failure->stops)->toBeTrue();
})->with([
    'the PEM itself' => [fn (): string => gitHubTestKey()],
    'not a key' => [fn (): string => base64_encode('not a key')],
    'cut short' => [fn (): string => substr(base64_encode(gitHubTestKey()), 0, 400)],
    'another kind of key' => [function (): string {
        openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']), $pem);

        return base64_encode($pem);
    }],
]);

test('a good key and client ID pass the check', function () {
    expect(fn () => app(GitHubApp::class)->ensureSettings())->not->toThrow(Throwable::class);
});

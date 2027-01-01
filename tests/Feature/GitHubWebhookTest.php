<?php

use App\Http\Middleware\EnsureGitHubSignature;
use App\Jobs\HandlePullRequestDelivery;
use App\Models\GitHubDelivery;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

const DELIVERY_ID = '0199a1b2-0000-4000-8000-000000000001';

beforeEach(function () {
    useGitHubWebhook();
    $this->logged = [];
    Event::listen(function (MessageLogged $event): void {
        $this->logged[] = [$event->level, $event->message, $event->context];
    });
});

function expectNothingKept(): void
{
    expect(GitHubDelivery::query()->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0);
}

test("GitHub's documented example passes the signature check", function () {
    config(['services.github.webhook_secret' => "It's a Secret to Everybody"]);

    deliver('Hello, World!', event: 'ping', headers: [
        'X-Hub-Signature-256' => 'sha256=757107ea0eb2509fc211221cce984b8a37570b6d7586c22c46f4379c8b043e17',
    ])->assertOk();
});

test('each action Hub uses is recorded and queued', function (string $action, array $changes) {
    $this->travelTo('2026-01-15 10:00:00');
    $payload = pullRequestPayload(['action' => $action, ...$changes]);

    deliver($payload, DELIVERY_ID)->assertStatus(202)->assertExactJson(['message' => 'Accepted.']);

    $delivery = GitHubDelivery::query()->sole();
    expect(Arr::except($delivery->attributesToArray(), 'id'))->toEqual([
        'delivery_id' => DELIVERY_ID,
        'action' => $action,
        'repository_id' => 1001,
        'repository_name' => 'example/demo',
        'number' => 7,
        'title' => 'Stop the kettle leaking',
        'body' => "The lid didn't seal.\n\nFixes DEMO-12",
        'url' => 'https://github.example.com/example/demo/pull/7',
        'head_branch' => 'feature/demo-12-the-kettle-leaks',
        'state' => $changes['pull_request.state'] ?? 'open',
        'draft' => $changes['pull_request.draft'] ?? false,
        'merged' => $changes['pull_request.merged'] ?? false,
        'pull_request_updated_at' => '2026-01-15T09:30:00.000000Z',
        'handled_at' => null,
        'created_at' => '2026-01-15T10:00:00.000000Z',
        'updated_at' => '2026-01-15T10:00:00.000000Z',
    ]);

    $job = DB::table('jobs')->sole();
    $command = unserialize(json_decode($job->payload, true)['data']['command']);
    expect($job->queue)->toBe('default')
        ->and($command)->toBeInstanceOf(HandlePullRequestDelivery::class)
        ->and($command->deliveryId)->toBe($delivery->id)
        ->and($job->payload)->not->toContain('kettle')->not->toContain('lid')->not->toContain('example');
})->with([
    'opened' => ['opened', []],
    'edited' => ['edited', []],
    'closed without merging' => ['closed', ['pull_request.state' => 'closed']],
    'merged' => ['closed', ['pull_request.state' => 'closed', 'pull_request.merged' => true]],
    'reopened' => ['reopened', []],
    'ready_for_review' => ['ready_for_review', []],
    'converted_to_draft' => ['converted_to_draft', ['pull_request.draft' => true]],
]);

test('what is not signed with the secret is refused, and leaves nothing behind', function (array $headers) {
    deliver(pullRequestPayload(), headers: $headers)
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'The signature is missing or wrong.']);

    expectNothingKept();
    expect($this->logged)->toBe([]);
})->with([
    'no signature' => [['X-Hub-Signature-256' => null]],
    'an empty one' => [['X-Hub-Signature-256' => '']],
    'another secret' => [fn (): array => ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', json_encode(pullRequestPayload()), 'another-secret')]],
    'another body' => [fn (): array => ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', json_encode(pullRequestPayload(['number' => 8])), GITHUB_TEST_SECRET)]],
    'no sha256= before it' => [fn (): array => ['X-Hub-Signature-256' => hash_hmac('sha256', json_encode(pullRequestPayload()), GITHUB_TEST_SECRET)]],
    'only the older SHA-1' => [fn (): array => [
        'X-Hub-Signature-256' => null,
        'X-Hub-Signature' => 'sha1='.hash_hmac('sha1', json_encode(pullRequestPayload()), GITHUB_TEST_SECRET),
    ]],
]);

test('with no secret set, everything is refused', function (?string $secret) {
    config(['services.github.webhook_secret' => $secret]);
    $signedWithNothing = 'sha256='.hash_hmac('sha256', json_encode(pullRequestPayload()), '');

    foreach ([[], ['X-Hub-Signature-256' => $signedWithNothing], ['X-Hub-Signature-256' => null]] as $headers) {
        deliver(pullRequestPayload(), headers: $headers)
            ->assertServiceUnavailable()
            ->assertExactJson(['message' => 'The GitHub webhook has no secret set.']);
    }

    expectNothingKept();
    expect($this->logged)->toBe([]);
})->with(['not set' => [null], 'empty' => ['']]);

test('a signed delivery Hub has no use for is ignored', function (string $event, array $payload) {
    deliver($payload, event: $event)
        ->assertOk()
        ->assertExactJson(['message' => 'Ignored: Hub has no use for this event.']);

    expectNothingKept();
    expect($this->logged)->toBe([]);
})->with([
    'ping' => ['ping', ['zen' => 'Made up.']],
    'installation' => ['installation', ['action' => 'created']],
    'installation_repositories' => ['installation_repositories', ['action' => 'added']],
    'github_app_authorization' => ['github_app_authorization', ['action' => 'revoked']],
    'another event with an action Hub uses' => ['issues', fn (): array => pullRequestPayload()],
    'labeled' => ['pull_request', fn (): array => pullRequestPayload(['action' => 'labeled'])],
    'synchronize' => ['pull_request', fn (): array => pullRequestPayload(['action' => 'synchronize'])],
]);

/**
 * Expect a refusal, and one line in the log that names the fields and gives nothing they held.
 *
 * @param  list<string>  $fields
 */
function expectUnreadable(array|string $payload, array $fields, ?string $id = DELIVERY_ID, array $headers = []): void
{
    deliver($payload, $id, headers: $headers)
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'The delivery could not be read.']);

    expectNothingKept();
    expect(test()->logged)->toHaveCount(1);
    [$level, $message, $context] = test()->logged[0];
    expect($level)->toBe('warning')
        ->and($message)->toBe('A signed GitHub delivery could not be read.')
        ->and($context['fields'])->toEqualCanonicalizing($fields)
        ->and(array_keys($context))->toBe(['delivery_id', 'fields'])
        ->and($context['delivery_id'])->toBe(in_array('delivery_id', $fields, true) ? null : DELIVERY_ID);
}

const EVERY_FIELD = [
    'action', 'repository.id', 'repository.full_name', 'pull_request.number', 'pull_request.title', 'pull_request.body',
    'pull_request.html_url', 'pull_request.head.ref', 'pull_request.head.repo', 'pull_request.state', 'pull_request.draft',
    'pull_request.merged', 'pull_request.updated_at',
];

test('a signed body that cannot be read is refused', function (string $body) {
    expectUnreadable($body, EVERY_FIELD);
})->with([
    'broken JSON' => ['{"action": "opened", "pull_request": {"title": "Secret'],
    'not UTF-8' => ["{\"action\": \"opened\xFF\"}"],
    'empty' => [''],
    'not an object' => ['"opened"'],
]);

test('a signed form with no payload that can be read is refused', function (string $body) {
    expectUnreadable($body, EVERY_FIELD, headers: ['Content-Type' => 'application/x-www-form-urlencoded']);
})->with(['none' => ['other=1'], 'a list' => ['payload[]=1'], 'broken JSON' => ['payload=%7B']]);

test('a field that is missing is refused', function (string $field) {
    $payload = pullRequestPayload();
    Arr::forget($payload, $field);

    expectUnreadable($payload, [$field]);
})->with(EVERY_FIELD);

test('a field of the wrong type is refused', function (string $field, mixed $value) {
    expectUnreadable(pullRequestPayload([$field => $value]), [$field]);
})->with([
    ['action', ['opened']],
    ['action', null],
    ['repository.id', '1001'],
    ['repository.full_name', 5],
    ['pull_request.number', '7'],
    ['pull_request.title', ['Secret']],
    ['pull_request.title', null],
    ['pull_request.body', 5],
    ['pull_request.html_url', 'javascript:alert(1)'],
    ['pull_request.head.ref', 5],
    ['pull_request.head.repo', 'example/demo'],
    ['pull_request.head.repo.id', '1001'],
    ['pull_request.head.repo.id', null],
    ['pull_request.state', 'merged'],
    ['pull_request.draft', 0],
    ['pull_request.merged', 'false'],
    ['pull_request.updated_at', 'yesterday'],
    ['pull_request.updated_at', 1768469400],
]);

// Both are put into the body as text, since json_encode() can't write either.
test('a number too big to store is refused', function () {
    $body = str_replace('"repository":{"id":1001,', '"repository":{"id":99999999999999999999,', json_encode(pullRequestPayload()), $replaced);

    expect($replaced)->toBe(1);
    expectUnreadable($body, ['repository.id']);
});

test('a body nested deeper than PHP reads is refused', function () {
    $nested = str_repeat('[', 513).str_repeat(']', 513);

    expectUnreadable('{"nested":'.$nested.','.substr(json_encode(pullRequestPayload()), 1), EVERY_FIELD);
});

test('a delivery id that is missing or not a UUID is refused', function (?string $id) {
    expectUnreadable(pullRequestPayload(), ['delivery_id'], $id ?? '', $id === null ? ['X-GitHub-Delivery' => null] : []);
})->with(['missing' => [null], 'empty' => [''], 'not a UUID' => ["secret'; --"]]);

test('a null merged is taken as not merged', function (string $action) {
    deliver(pullRequestPayload(['action' => $action, 'pull_request.merged' => null]))->assertStatus(202);

    expect(GitHubDelivery::query()->sole()->merged)->toBeFalse();
})->with(['opened', 'edited']);

test('a pull request from another repository is ignored, and nothing of it is kept or logged', function (string $path, mixed $value) {
    deliver(pullRequestPayload([$path => $value]))
        ->assertOk()
        ->assertExactJson(['message' => "Ignored: the pull request isn't from a branch of this repository."]);

    expectNothingKept();
    expect($this->logged)->toBe([]);
})->with([
    'a fork' => ['pull_request.head.repo.id', 1002],
    'one that is gone' => ['pull_request.head.repo', null],
]);

test("a repository that is itself a fork has its own branches' pull requests accepted", function () {
    deliver(pullRequestPayload(['pull_request.head.repo.fork' => true]))->assertStatus(202);
});

test('text is kept as it is sent', function (string $field, string $column, ?string $sent, ?string $kept) {
    deliver(pullRequestPayload([$field => $sent]))->assertStatus(202);

    expect(GitHubDelivery::query()->sole()->getAttribute($column))->toBe($kept);
})->with([
    'spaces around a title' => ['pull_request.title', 'title', '  Kettle  ', '  Kettle  '],
    'an empty body' => ['pull_request.body', 'body', '', ''],
    'no body' => ['pull_request.body', 'body', null, null],
    'a long title' => ['pull_request.title', 'title', str_repeat('é', 2000), str_repeat('é', 2000)],
    // The one exception, as Postgres can't store it.
    'a NUL in a title' => ['pull_request.title', 'title', "Ket\0tle", 'Kettle'],
]);

test("the pull request's time is stored in UTC", function (string $sent) {
    deliver(pullRequestPayload(['pull_request.updated_at' => $sent]))->assertStatus(202);

    expect(GitHubDelivery::query()->sole()->pull_request_updated_at->toDateTimeString())->toBe('2026-01-15 09:30:00');
})->with([
    '2026-01-15T09:30:00Z',
    '2026-01-15T09:30:00.123Z',
    '2026-01-15T09:30:00+00:00',
    '2026-01-15T09:30:00.123+00:00',
    '2026-01-15T19:30:00+10:00',
]);

test('a delivery sent as a form is accepted', function () {
    $body = http_build_query(['payload' => json_encode(pullRequestPayload(['pull_request.title' => '  Kettle & lid  ']))]);

    deliver($body, headers: ['Content-Type' => 'application/x-www-form-urlencoded'])->assertStatus(202);

    expect(GitHubDelivery::query()->sole()->title)->toBe('  Kettle & lid  ')
        ->and(DB::table('jobs')->count())->toBe(1);
});

test('the route has the signature check and nothing else: no session, cookies, CSRF check or rate limit', function () {
    $route = Route::getRoutes()->getByName('webhooks.github');

    expect($route->uri())->toBe('webhooks/github')
        ->and($route->methods())->toBe(['POST'])
        ->and(app(Router::class)->gatherRouteMiddleware($route))->toBe([EnsureGitHubSignature::class])
        ->and(deliver(pullRequestPayload())->headers->getCookies())->toBe([]);
});

test('a wrong method or address is refused in JSON, even when a page is asked for', function (string $method, string $address, int $status) {
    $this->call($method, $address, server: ['HTTP_ACCEPT' => 'text/html'])
        ->assertStatus($status)
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonStructure(['message']);
})->with([
    'a browser' => ['GET', '/webhooks/github', 405],
    'no such webhook' => ['POST', '/webhooks/nothing', 404],
    'an address that is not UTF-8' => ['POST', '/webhooks/github%FF', 400],
]);

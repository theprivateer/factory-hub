<?php

use App\Actions\Programs\CreateProgramToken;
use App\Enums\IssueStatus;
use App\Models\Program;
use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Client;
use Livewire\Features\SupportTesting\Testable;
use Spatie\Backup\Config\Config;
use Symfony\Component\Mailer\SentMessage;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * What a config file gives with these environment variables, which are put back afterwards.
 *
 * @param  string  $file  in config/
 * @param  array<string, string|null>  $settings  null for one that isn't set at all
 * @return array<string, mixed>
 */
function configFileWith(string $file, array $settings): array
{
    [$server, $environment] = [$_SERVER, $_ENV];
    $process = [];

    foreach ($settings as $name => $value) {
        $process[$name] = getenv($name);

        if ($value === null) {
            // env() reads all three.
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
        } else {
            $_SERVER[$name] = $value;
        }
    }

    try {
        return require config_path($file);
    } finally {
        [$_SERVER, $_ENV] = [$server, $environment];

        foreach ($process as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }
}

const BACKUP_TEST_PASSWORD = 'a-made-up-archive-password';

/**
 * Load config/backup.php as it would be with these settings, and have the commands built again, as each keeps the config
 * it was built with. A command run with --config leaves its own config behind, so load again after one.
 *
 * @param  array<string, string>  $settings  environment variables
 * @param  array<string, mixed>  $changes  to the loaded config, by key
 */
function loadBackupConfig(array $settings = [], array $changes = []): void
{
    config(['backup' => configFileWith('backup.php', [
        'BACKUP_DISK' => 'backups_test',
        'BACKUP_ARCHIVE_PASSWORD' => BACKUP_TEST_PASSWORD,
        'BACKUP_MAIL_TO' => 'you@example.com',
        'MAIL_FROM_ADDRESS' => 'hub@example.com',
        ...$settings,
    ])]);
    config($changes);
    Config::rebind();
    app(Kernel::class)->setArtisan(null);
}

/**
 * @return list<array{to: string, from: string, text: string}>
 */
function sentBackupMail(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()->map(fn (SentMessage $message): array => [
        'to' => $message->getOriginalMessage()->getTo()[0]->getAddress(),
        'from' => $message->getOriginalMessage()->getFrom()[0]->getAddress(),
        'text' => $message->getOriginalMessage()->getTextBody(),
    ])->values()->all();
}

/**
 * What's logged while something runs, with traces that keep their arguments, as they do where
 * `zend.exception_ignore_args` is off. Each entry is its message, then its exception, trace and all.
 *
 * @return list<string>
 */
function loggedWithArguments(Closure $do): array
{
    $logged = [];
    Event::listen(function (MessageLogged $message) use (&$logged): void {
        $logged[] = $message->message.' '.($message->context['exception'] ?? '');
    });

    // With this off, a trace shows the first 15 characters of each argument. PHP's production settings turn it on.
    $ignoresArguments = ini_set('zend.exception_ignore_args', '0');

    try {
        $do();
    } finally {
        ini_set('zend.exception_ignore_args', (string) $ignoresArguments);
    }

    return $logged;
}

/**
 * The schedule, built again from routes/console.php, so that it follows the config as it is now.
 */
function reloadSchedule(): Schedule
{
    app()->instance(Schedule::class, $schedule = new Schedule);
    ScheduleFacade::clearResolvedInstance(Schedule::class);

    require base_path('routes/console.php');

    return $schedule;
}

/**
 * Keep files on the R2 disk, with made-up settings. Signing a URL needs no network; give a handler to answer requests.
 */
function useR2Disk(?callable $handler = null): void
{
    config([
        'filesystems.files.disk' => 'files_r2',
        'filesystems.disks.files_r2.key' => 'test-key',
        'filesystems.disks.files_r2.secret' => 'test-secret',
        'filesystems.disks.files_r2.bucket' => 'test-bucket',
        'filesystems.disks.files_r2.endpoint' => 'https://example.r2.cloudflarestorage.com',
        'filesystems.disks.files_r2.handler' => $handler ?? fn () => throw new RuntimeException('A test made a request to R2.'),
    ]);
    Storage::forgetDisk('files_r2');
}

/**
 * The titles in a page's list, in order.
 *
 * @return list<string>
 */
function listedTitles(Testable|string $page): array
{
    $html = $page instanceof Testable ? $page->html() : $page;
    $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    return array_map(
        fn (Element $link): string => trim($link->textContent),
        iterator_to_array($document->querySelectorAll('[data-flux-row] a'), false),
    );
}

/**
 * A page as a browser would read it.
 */
function issueDocument(Testable|string $page): HTMLDocument
{
    return HTMLDocument::createFromString('<!DOCTYPE html>'.($page instanceof Testable ? $page->html() : $page), LIBXML_NOERROR);
}

/**
 * The text of each element a selector matches, with its white space tidied.
 *
 * @return list<string>
 */
function shownTexts(Testable|string $page, string $selector): array
{
    return array_map(
        fn (Element $element): string => trim(preg_replace('/\s+/', ' ', $element->textContent)),
        iterator_to_array(issueDocument($page)->querySelectorAll($selector), false),
    );
}

/**
 * Expect a component to have asked for a toast with this text.
 */
function expectToast(Testable $page, string $text): void
{
    $page->assertDispatched('toast-show', fn (string $name, array $params): bool => $params['slots']['text'] === $text);
}

/**
 * What an MCP client keeps to itself until it swaps its code.
 */
const MCP_VERIFIER = 'a-verifier-of-more-than-forty-three-characters-for-mcp-tests';

/**
 * Leave the last request behind: who was signed in for it, by a session or a token, and what its controllers kept.
 */
function asANewRequest(): void
{
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $route->flushController();
    }

    Auth::forgetGuards();
    // A token's guard becomes the default one.
    Auth::shouldUse('web');
}

/**
 * Call /mcp as an MCP client does, with a token or none.
 *
 * @param  array<string, mixed>  $params
 * @param  array<string, string>  $headers
 */
function askHub(?string $token, string $method, array $params = [], array $headers = []): TestResponse
{
    asANewRequest();

    return test()->postJson(
        '/mcp',
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params],
        [...($token === null ? [] : ['Authorization' => "Bearer {$token}"]), ...$headers],
    );
}

/**
 * Call one of Hub's tools.
 *
 * @param  array<string, mixed>  $arguments
 */
function askHubTool(?string $token, string $tool, array $arguments = []): TestResponse
{
    return askHub($token, 'tools/call', ['name' => $tool, 'arguments' => (object) $arguments]);
}

/**
 * Call the HTTP API as a program does, with a token or none. A GET's arguments go in the address.
 *
 * @param  string  $address  after /api/v1/
 * @param  array<mixed>  $arguments
 * @param  array<string, string>  $headers
 */
function askApi(?string $token, string $method, string $address, array $arguments = [], array $headers = []): TestResponse
{
    asANewRequest();

    return test()->json(
        $method,
        "/api/v1/{$address}",
        $arguments,
        [...($token === null ? [] : ['Authorization' => "Bearer {$token}"]), ...$headers],
    );
}

/**
 * Every route under /api, from the router, so that a new one can't be missed.
 *
 * @return list<RegisteredRoute>
 */
function apiRoutes(): array
{
    return array_values(array_filter(
        Route::getRoutes()->getRoutes(),
        fn (RegisteredRoute $route): bool => str_starts_with($route->uri(), 'api'),
    ));
}

function askHubWhoIAm(?string $token): TestResponse
{
    return askHubTool($token, 'whoami');
}

/**
 * A new program's token for /mcp.
 */
function mcpToken(?Program $program = null): string
{
    return app(CreateProgramToken::class)->handle($program ?? Program::factory()->create(['name' => 'Factory']), 'Runner');
}

/**
 * A tool's reply that worked: its structured content, after checking that the JSON text beside it says the same.
 *
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function toolData(string $token, string $tool, array $arguments = []): array
{
    $result = askHubTool($token, $tool, $arguments)->assertOk()->json('result');

    expect($result['isError'])->toBeFalse($result['content'][0]['text'])
        ->and(json_decode($result['content'][1]['text'], true))->toBe($result['structuredContent']);

    return $result['structuredContent'];
}

/**
 * What a tool says when it refuses.
 *
 * @param  array<string, mixed>  $arguments
 */
function toolError(string $token, string $tool, array $arguments = []): string
{
    $result = askHubTool($token, $tool, $arguments)->assertOk()->json('result');

    expect($result['isError'])->toBeTrue()
        ->and($result)->not->toHaveKey('structuredContent')
        ->and($result['content'])->toHaveCount(1);

    return $result['content'][0]['text'];
}

/**
 * An MCP client that has registered itself.
 */
function registeredClient(string $address = 'http://localhost:53682/callback', string $name = 'Claude Code'): Client
{
    $id = test()->postJson('/oauth/register', ['client_name' => $name, 'redirect_uris' => [$address]])->assertCreated()->json('client_id');

    return Client::query()->findOrFail($id);
}

/**
 * Where an MCP client sends a person to approve it.
 *
 * @param  array<string, string|list<string>|null>  $changes  null leaves a value out
 */
function approvalUrl(Client $client, array $changes = []): string
{
    return url('/oauth/authorize').'?'.http_build_query([
        'client_id' => $client->id,
        'redirect_uri' => $client->redirect_uris[0],
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'state' => 'the-state',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', MCP_VERIFIER, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
        ...$changes,
    ]);
}

/**
 * Open the approval page and press Connect, and give back the code the client is sent.
 *
 * @param  array<string, string>  $changes  to what the client asks for, as in approvalUrl()
 */
function codeFor(User $person, Client $client, ?string $address = null, array $changes = []): string
{
    $address ??= $client->redirect_uris[0];
    asANewRequest();
    $page = test()->actingAs($person)->get(approvalUrl($client, ['redirect_uri' => $address, ...$changes]))->assertOk();
    $authToken = issueDocument($page->getContent())->querySelector('input[name="auth_token"]')->getAttribute('value');

    $goesTo = test()->post('/oauth/authorize', ['auth_token' => $authToken])->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($goesTo, PHP_URL_QUERY), $query);

    expect($goesTo)->toStartWith("{$address}?")
        ->and($query['state'])->toBe('the-state');

    return $query['code'];
}

/**
 * @param  array<string, mixed>  $changes
 */
function swapCode(Client $client, string $code, array $changes = []): TestResponse
{
    asANewRequest();

    return test()->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $client->id,
        'redirect_uri' => $client->redirect_uris[0],
        'code_verifier' => MCP_VERIFIER,
        'code' => $code,
        ...$changes,
    ]);
}

/**
 * @param  array<string, mixed>  $changes
 */
function swapRefreshToken(Client $client, string $refreshToken, array $changes = []): TestResponse
{
    asANewRequest();

    return test()->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $client->id,
        'refresh_token' => $refreshToken,
        ...$changes,
    ]);
}

/**
 * Connect a person through a client.
 *
 * @return array{access_token: string, refresh_token: string, expires_in: int}
 */
function connectedTokens(User $person, Client $client): array
{
    return swapCode($client, codeFor($person, $client))->assertOk()->json();
}

/**
 * The error messages, by field, that an action refuses with.
 *
 * @return array<string, list<string>>
 */
function refusal(Closure $attempt): array
{
    try {
        $attempt();
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    return [];
}

/**
 * The secret the tests' GitHub deliveries are signed with.
 */
const GITHUB_TEST_SECRET = 'a-made-up-webhook-secret';

/**
 * Take GitHub's deliveries, on the real queue. What's logged isn't written anywhere.
 */
function useGitHubWebhook(): void
{
    config([
        'services.github.webhook_secret' => GITHUB_TEST_SECRET,
        'queue.default' => 'database',
        'logging.default' => 'null',
    ]);
}

/**
 * A made-up `pull_request` payload in the shape GitHub sends.
 *
 * @param  array<string, mixed>  $changes  by path, such as `pull_request.title`
 * @return array<string, mixed>
 */
function pullRequestPayload(array $changes = []): array
{
    $payload = json_decode((string) file_get_contents(__DIR__.'/Fixtures/GitHub/pull_request.json'), true, flags: JSON_THROW_ON_ERROR);

    foreach ($changes as $path => $value) {
        data_set($payload, $path, $value);
    }

    return $payload;
}

/**
 * Send a delivery as GitHub does: signed, over the exact bytes sent.
 *
 * @param  array<string, mixed>|string  $payload  text is sent as it is
 * @param  array<string, string|null>  $headers  null leaves one out
 */
function deliver(array|string $payload, ?string $id = null, string $event = 'pull_request', array $headers = []): TestResponse
{
    $body = is_string($payload) ? $payload : json_encode($payload, JSON_THROW_ON_ERROR);
    $headers = array_filter([
        'Content-Type' => 'application/json',
        'X-GitHub-Event' => $event,
        'X-GitHub-Delivery' => $id ?? (string) Str::uuid(),
        'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, GITHUB_TEST_SECRET),
        ...$headers,
    ], fn (?string $value): bool => $value !== null);

    $server = [];
    foreach ($headers as $name => $value) {
        $name = strtoupper(strtr($name, '-', '_'));
        $server[$name === 'CONTENT_TYPE' ? $name : "HTTP_{$name}"] = $value;
    }

    // PHP reads a form's fields from the body itself. A test has to give both.
    $fields = [];
    if (($headers['Content-Type'] ?? null) === 'application/x-www-form-urlencoded') {
        parse_str($body, $fields);
    }

    return test()->call('POST', '/webhooks/github', $fields, server: $server, content: $body);
}

/**
 * What the tests' GitHub App signs in with. GitHub gives a token of no fixed length or form.
 */
const GITHUB_TEST_CLIENT_ID = 'Iv0.made-up-client-id';
const GITHUB_TEST_TOKEN = 'ghs_5005_made.up-installation_token';

/**
 * A private key as GitHub's PEM file has it, made when the tests run and never written down.
 */
function gitHubTestKey(): string
{
    static $pem = null;

    if ($pem === null) {
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $wrapped);
        // PHP writes PKCS#8, and GitHub PKCS#1, which is what's inside it after the first 26 bytes.
        $der = substr(base64_decode(preg_replace('/-----.+?-----|\s/', '', $wrapped)), 26);
        $pem = "-----BEGIN RSA PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END RSA PRIVATE KEY-----\n";
    }

    return $pem;
}

/**
 * Set Hub up to read from GitHub as its app.
 */
function useGitHubApp(): void
{
    config([
        'services.github.app_client_id' => GITHUB_TEST_CLIENT_ID,
        'services.github.app_private_key' => base64_encode(gitHubTestKey()),
    ]);
}

/**
 * A made-up pull request as GitHub's API gives it: what a delivery says of it, with its repository under `base`.
 *
 * @param  array<string, mixed>  $changes  by path, such as `title` or `base.repo.id`
 * @return array<string, mixed>
 */
function pullRequestAnswer(array $changes = []): array
{
    $payload = pullRequestPayload();
    $answer = $payload['pull_request'];
    $answer['base']['repo'] = $payload['repository'];

    foreach ($changes as $path => $value) {
        data_set($answer, $path, $value);
    }

    return $answer;
}

/**
 * Answer as GitHub's API. Anything else that's asked for fails the test.
 *
 * @param  Closure(string): mixed  $pullRequest  given a path such as `example/demo/pulls/7`, what GitHub has there: an
 *                                               answer, a closure that makes a response, or null for none
 * @param  array<string, Closure>  $signIn  a response to give instead, by `installations` or `token`
 */
function fakeGitHub(Closure $pullRequest, array $signIn = []): void
{
    Http::fake(function (Request $request) use ($pullRequest, $signIn) {
        $asked = $request->method().' '.Str::after($request->url(), 'https://api.github.com/');

        if ($asked === 'GET app/installations') {
            return ($signIn['installations'] ?? fn () => Http::response([['id' => 5005, 'account' => ['id' => 3004]]]))($request);
        }

        if ($asked === 'POST app/installations/5005/access_tokens') {
            return ($signIn['token'] ?? fn () => Http::response([
                'token' => GITHUB_TEST_TOKEN,
                'expires_at' => now()->addHour()->format('Y-m-d\TH:i:s\Z'),
            ], 201))($request);
        }

        $answer = str_starts_with($asked, 'GET ') ? $pullRequest(Str::after($asked, 'GET repos/')) : null;

        return match (true) {
            $answer instanceof Closure => $answer($request),
            is_array($answer) => Http::response($answer),
            default => null,
        };
    });
}

const LINEAR_TEST_KEY = 'lin_api_made-up-key-for-tests';

/**
 * A made-up team as Linear's API gives it.
 *
 * @return array<string, mixed>
 */
function linearTeam(string $key, string $name, ?string $id = null): array
{
    return ['id' => $id ?? "team-{$key}", 'name' => $name, 'key' => $key];
}

/**
 * A made-up label as Linear's API gives it, in the workspace unless it's given a team.
 *
 * @param  array<string, mixed>  $changes
 * @param  string|null  $team  a team's key
 * @param  string|null  $group  a group's id
 * @return array<string, mixed>
 */
function linearLabel(string $name, array $changes = [], ?string $team = null, ?string $group = null): array
{
    return [
        'id' => implode('-', array_filter(['label', $name, $team])),
        'name' => $name,
        'color' => '#26B5CE',
        'description' => null,
        'isGroup' => false,
        'groupType' => null,
        'createdAt' => '2026-01-01T00:00:00.000Z',
        'parent' => $group === null ? null : ['id' => $group],
        'team' => $team === null ? null : ['key' => $team],
        'retiredBy' => null,
        ...$changes,
    ];
}

/**
 * A made-up group of labels, with the id `group-<name>` in the workspace.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function linearGroup(string $name, array $changes = [], ?string $team = null): array
{
    return linearLabel($name, [
        'id' => implode('-', array_filter(['group', $name, $team])),
        'isGroup' => true,
        'groupType' => 'singleSelect',
        ...$changes,
    ], $team);
}

/**
 * A made-up project as Linear's API gives it, with no summary or description.
 *
 * @param  array<string, mixed>  $changes
 * @param  list<string>  $teams  their keys
 * @return array<string, mixed>
 */
function linearProject(string $name, array $changes = [], array $teams = ['GRDN'], string $status = 'backlog'): array
{
    return [
        'id' => "project-{$name}",
        'name' => $name,
        'description' => '',
        'content' => null,
        'trashed' => null,
        'createdAt' => '2025-03-04T05:06:07.890Z',
        'status' => ['type' => $status],
        'teams' => [
            'nodes' => array_map(fn (string $key): array => ['id' => "team-{$key}", 'key' => $key], $teams),
            'pageInfo' => ['hasNextPage' => false],
        ],
        ...$changes,
    ];
}

/**
 * A made-up issue as Linear's API gives it, with the id `issue-<identifier>`, in the team `team-<key>`.
 *
 * @param  array<string, mixed>  $changes
 * @param  string  $status  one of Hub's, by its name
 * @param  list<string>  $labels  their ids
 * @param  list<array<string, mixed>>  $relations  those that go from it, from linearRelation()
 * @param  string|null  $parent  another's identifier
 * @return array<string, mixed>
 */
function linearIssue(string $identifier, array $changes = [], string $status = 'Todo', array $labels = [], array $relations = [], ?string $parent = null): array
{
    [$key, $number] = explode('-', $identifier);
    $types = collect(IssueStatus::cases())->mapWithKeys(fn (IssueStatus $status): array => [$status->label() => $status->type()->value]);

    return [
        'id' => "issue-{$identifier}",
        'number' => (int) $number,
        'title' => "Job {$identifier}",
        'description' => "About {$identifier}.",
        'priority' => 0,
        'createdAt' => '2025-03-04T05:06:07.890Z',
        'updatedAt' => '2025-04-05T06:07:08.999Z',
        'startedAt' => null,
        'completedAt' => null,
        'trashed' => null,
        'labelIds' => $labels,
        'previousIdentifiers' => [],
        'state' => ['name' => $status, 'type' => $types[$status]],
        'team' => ['id' => "team-{$key}", 'key' => $key],
        'project' => null,
        'parent' => $parent === null ? null : ['id' => "issue-{$parent}"],
        'relations' => ['nodes' => $relations, 'pageInfo' => ['hasNextPage' => false]],
        ...$changes,
    ];
}

/**
 * A made-up link as Linear's API gives it, on the issue it goes from.
 *
 * @param  string  $type  `blocks`, `duplicate`, `related` or `similar`
 * @return array<string, mixed>
 */
function linearRelation(string $from, string $type, string $to, ?string $id = null): array
{
    return ['id' => $id ?? "relation-{$from}-{$type}-{$to}", 'type' => $type, 'relatedIssue' => ['id' => "issue-{$to}"]];
}

/**
 * Run the import, and give what it prints with its white space tidied, a line to each.
 */
function importFromLinear(int $exitCode = 0): string
{
    $code = Artisan::call('linear:import');
    $output = trim((string) preg_replace('/[^\S\n]+/', ' ', Artisan::output()));

    expect($code)->toBe($exitCode, $output);

    return $output;
}

/**
 * Every row an import can write but people, times included.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function rowsFromLinear(): array
{
    $tables = [
        'projects', 'label_groups', 'labels', 'linear_records', 'initiatives', 'initiative_changes', 'description_versions',
        'issues', 'issue_label', 'issue_status_changes', 'issue_changes', 'issue_links',
    ];

    return collect($tables)
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)
            ->when($table === 'issue_label', fn (Builder $query) => $query->orderBy('issue_id')->orderBy('label_id'), fn (Builder $query) => $query->orderBy('id'))
            ->get()->map(fn (object $row): array => (array) $row)->all()])
        ->all();
}

/**
 * @return list<array<string, mixed>>
 */
function peopleRows(): array
{
    return DB::table('users')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
}

/**
 * Import again, an hour later, and expect nothing at all to have changed.
 */
function expectASecondRunToChangeNothing(): void
{
    $rows = rowsFromLinear();
    $people = peopleRows();
    test()->travel(1)->hour();

    expect(importFromLinear())->toEndWith('Nothing changed: Hub already matches Linear.')
        ->and(rowsFromLinear())->toBe($rows)
        ->and(peopleRows())->toBe($people);
}

/**
 * Answer as Linear's API, two things to a page, with only the fields that are asked for. Call it again to change what
 * Linear has. Anything else that's asked for fails the test.
 *
 * @param  list<array<string, mixed>>  $teams
 * @param  list<array<string, mixed>>  $labels
 * @param  (Closure(string, int, Request): mixed)|null  $instead  given `teams`, `issueLabels`, `projects` or `issues` and
 *                                                                the page's number, a response to give instead, or null
 *                                                                for the usual one
 * @param  list<array<string, mixed>>  $projects
 * @param  list<array<string, mixed>>  $issues
 */
function fakeLinear(array $teams, array $labels = [], ?Closure $instead = null, array $projects = [], array $issues = []): void
{
    config(['services.linear.api_key' => LINEAR_TEST_KEY]);

    // The first fake to answer wins, so there's only ever one, and it reads what Linear has now.
    $isFaked = app()->bound('tests.linear');
    app()->instance('tests.linear', ['teams' => $teams, 'issueLabels' => $labels, 'projects' => $projects, 'issues' => $issues, 'instead' => $instead]);

    if ($isFaked) {
        return;
    }

    Http::fake(function (Request $request) {
        if ("{$request->method()} {$request->url()}" !== 'POST https://api.linear.app/graphql') {
            return null;
        }

        $linear = app('tests.linear');
        ['query' => $query, 'variables' => $variables] = $request->data();
        // The first list in it, as a project has a list of teams too.
        $list = Str::match('/(teams|issueLabels|projects|issues)\(/', $query);
        $start = (int) Str::after((string) $variables['after'], 'cursor-');
        $answer = $linear['instead'] === null ? null : $linear['instead']($list, intdiv($start, 2) + 1, $request);

        return $answer ?? Http::response(['data' => [$list => [
            'nodes' => array_map(
                fn (array $node): array => array_filter($node, fn (string $field): bool => preg_match("/\b{$field}\b/", $query) === 1, ARRAY_FILTER_USE_KEY),
                array_slice($linear[$list], $start, 2),
            ),
            'pageInfo' => ['hasNextPage' => $start + 2 < count($linear[$list]), 'endCursor' => 'cursor-'.($start + 2)],
        ]]]);
    });
}

/**
 * Run a real worker until no job is ready.
 */
function runQueueWorker(): void
{
    // The memory limit is for the whole process, which other tests have filled: past it, the worker stops early.
    $status = Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);

    // The worker leaves its own handlers behind, and Ctrl-C would no longer stop the tests.
    if (extension_loaded('pcntl')) {
        array_map(fn (int $signal): bool => pcntl_signal($signal, SIG_DFL), [SIGQUIT, SIGTERM, SIGINT, SIGUSR2, SIGCONT, SIGALRM]);
    }

    expect($status)->toBe(0);
}

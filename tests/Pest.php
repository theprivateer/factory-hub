<?php

use App\Actions\Programs\CreateProgramToken;
use App\Models\Program;
use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Client;
use Livewire\Features\SupportTesting\Testable;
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

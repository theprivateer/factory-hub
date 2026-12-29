<?php

use App\Actions\Connections\ListConnections;
use App\Actions\People\RemovePerson;
use App\Actions\Programs\CreateProgramToken;
use App\Enums\Role;
use App\Models\Program;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\DeviceCode;
use Laravel\Passport\Passport;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

const CONNECTION_VERIFIER = 'a-verifier-of-more-than-forty-three-characters-for-tests';

beforeEach(function () {
    // In place of Hub's approval page (OAuth/ConnectingTest). This one gives what the approval has to send back.
    Passport::authorizationView(fn (array $parameters) => response()->json(['auth_token' => $parameters['authToken']]));
    Route::middleware('token-auth')->get('/test-api/whoami', fn (): array => []);

    $this->admin = User::factory()->admin()->create(['name' => 'Ada Admin']);
    $this->person = User::factory()->create(['name' => 'Max Member']);
    $this->client = connectionClient('Claude');
    $this->actingAs($this->admin);
});

function connectionsSection(): Testable
{
    return Livewire::test('admin-connections');
}

/**
 * A client as an MCP client registers itself: public, with a redirect of its own.
 */
function connectionClient(string $name): Client
{
    return app(ClientRepository::class)->createAuthorizationCodeGrantClient($name, ['http://localhost/callback'], confidential: false);
}

/**
 * The code a client gets once a person has approved it.
 */
function approvedCode(User $person, Client $client): string
{
    // A route keeps its controller between a test's requests, and Passport's keeps whoever was signed in at the first.
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $route->flushController();
    }

    Auth::forgetGuards();
    test()->actingAs($person);

    $authToken = test()->get('/oauth/authorize?'.http_build_query([
        'client_id' => $client->id,
        'redirect_uri' => 'http://localhost/callback',
        'response_type' => 'code',
        'scope' => '',
        'state' => 'state',
        'prompt' => 'consent',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', CONNECTION_VERIFIER, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
    ]))->assertOk()->json('auth_token');

    $redirect = test()->post('/oauth/authorize', ['state' => 'state', 'client_id' => $client->id, 'auth_token' => $authToken])
        ->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);

    expect(DB::table('oauth_auth_codes')->where('user_id', $person->id)->where('client_id', $client->id)->exists())->toBeTrue();

    test()->actingAs(test()->admin);

    return $query['code'];
}

function redeemCode(Client $client, string $code): TestResponse
{
    return test()->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $client->id,
        'redirect_uri' => 'http://localhost/callback',
        'code_verifier' => CONNECTION_VERIFIER,
        'code' => $code,
    ]);
}

function refreshConnection(Client $client, string $refreshToken): TestResponse
{
    return test()->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $client->id,
        'refresh_token' => $refreshToken,
    ]);
}

/**
 * Connect a person through a client, as an MCP client does.
 *
 * @return array{access_token: string, refresh_token: string}
 */
function connectPerson(User $person, Client $client): array
{
    return redeemCode($client, approvedCode($person, $client))->assertOk()->json();
}

/**
 * The status a call with an access token gets, as a fresh request would. The admin is signed in again after it.
 */
function statusWithConnection(string $accessToken): int
{
    Auth::forgetGuards();
    $status = test()->withToken($accessToken)->getJson('/test-api/whoami')->status();
    test()->flushHeaders();
    test()->actingAs(test()->admin);

    return $status;
}

describe('the list', function () {
    test('nobody has connected anything', function () {
        connectionsSection()->assertSee('Nobody has connected an MCP client yet.');
    });

    test('a connection shows the person, the client, when it was made and when it was last used', function () {
        $tokens = connectPerson($this->person, $this->client);

        expect(shownTexts(connectionsSection(), '[data-flux-row]'))->toHaveCount(1)
            ->and(shownTexts(connectionsSection(), '[data-flux-row]')[0])->toContain('Max Member', 'Claude', 'Never');

        expect(statusWithConnection($tokens['access_token']))->toBe(200)
            ->and(shownTexts(connectionsSection(), '[data-flux-row]')[0])->not->toContain('Never');
    });

    test('one that has been refreshed is listed once, with its first and latest times', function () {
        $first = connectPerson($this->person, $this->client);
        $firstId = Token::query()->sole()->getKey();
        $second = refreshConnection($this->client, $first['refresh_token'])->assertOk()->json();

        expect(statusWithConnection($first['access_token']))->toBe(401)
            ->and(statusWithConnection($second['access_token']))->toBe(200);

        // The newer hasn't been used, so the last use is the one before it was made.
        Token::query()->whereKey($firstId)->update(['created_at' => '2026-12-01 09:00:00', 'last_used_at' => '2026-12-02 09:00:00']);
        Token::query()->whereKeyNot($firstId)->update(['created_at' => '2026-12-03 09:00:00', 'last_used_at' => null]);

        $connection = app(ListConnections::class)->handle()->sole();
        expect($connection->connectedAt->toDateTimeString())->toBe('2026-12-01 09:00:00')
            ->and($connection->lastUsedAt->toDateTimeString())->toBe('2026-12-02 09:00:00');

        Token::query()->whereKeyNot($firstId)->update(['last_used_at' => '2026-12-04 09:00:00']);
        expect(app(ListConnections::class)->handle()->sole()->lastUsedAt->toDateTimeString())->toBe('2026-12-04 09:00:00');
    });

    test('one is listed while either of its tokens works', function (array $access, array $refresh, bool $listed) {
        connectPerson($this->person, $this->client);
        Token::query()->update($access);
        RefreshToken::query()->update($refresh);

        expect(app(ListConnections::class)->handle())->toHaveCount($listed ? 1 : 0);
    })->with(function (): array {
        $over = ['expires_at' => '2020-01-01 00:00:00'];
        $revoked = ['revoked' => true];
        $works = ['revoked' => false];

        return [
            'the access token has run out' => [$over, $works, true],
            'the access token is revoked' => [$revoked, $works, true],
            'the refresh token has run out' => [$works, $over, true],
            'both have run out' => [$over, $over, false],
            'both are revoked' => [$revoked, $revoked, false],
            'one of each' => [$over, $revoked, false],
        ];
    });

    test('they are ordered by person, then client', function () {
        $zed = connectionClient('Zed');
        connectPerson($this->person, $zed);
        connectPerson($this->person, $this->client);
        connectPerson($this->admin, $zed);

        expect(app(ListConnections::class)->handle()->map(fn ($connection): string => "{$connection->personName}, {$connection->clientName}")->all())
            ->toBe(['Ada Admin, Zed', 'Max Member, Claude', 'Max Member, Zed']);
    });

    test("tokens made by name, a program's tokens and a revoked client are left out", function () {
        app(ClientRepository::class)->createPersonalAccessGrantClient('Hub people', 'users');
        $this->person->createToken('Laptop');
        app(CreateProgramToken::class)->handle(Program::factory()->create(['id' => $this->person->id]), 'Runner');
        connectPerson($this->person, $this->client);
        $this->client->forceFill(['revoked' => true])->save();

        expect(Token::query()->count())->toBe(3)
            ->and(app(ListConnections::class)->handle())->toHaveCount(0);
    });

    test('names are escaped, since a client chooses its own', function () {
        connectPerson($this->person, connectionClient('"><script>alert(1)</script>'));

        connectionsSection()->assertSee('<script>alert(1)</script>')->assertDontSee('<script>alert(1)</script>', escape: false);
    });

    test('someone renamed or removed is listed again', function () {
        connectPerson($this->person, $this->client);
        $page = connectionsSection()->assertSee('Max Member');

        $this->person->update(['name' => 'Maxine Member']);
        $page->dispatch('people-changed')->assertSee('Maxine Member');

        app(RemovePerson::class)->handle($this->admin, $this->person);
        $page->dispatch('people-changed')->assertDontSee('Maxine Member')->assertSee('Nobody has connected an MCP client yet.');
    });
});

describe('revoking', function () {
    test('the access token, the refresh token and an unused code all stop at once', function () {
        $tokens = connectPerson($this->person, $this->client);
        $code = approvedCode($this->person, $this->client);
        expect(statusWithConnection($tokens['access_token']))->toBe(200);

        $page = connectionsSection()->call('revoke', $this->person->id, $this->client->id)
            ->assertJs("document.getElementById('connections')?.focus()")->assertSee('Nobody has connected an MCP client yet.');

        expectToast($page, "Max Member's connection to Claude revoked.");
        expect(statusWithConnection($tokens['access_token']))->toBe(401);
        refreshConnection($this->client, $tokens['refresh_token'])->assertBadRequest();
        redeemCode($this->client, $code)->assertBadRequest();
        expect(app(ListConnections::class)->handle())->toHaveCount(0);
    });

    test('a refresh token whose access token has already run out or been revoked stops too', function (array $access) {
        $tokens = connectPerson($this->person, $this->client);
        Token::query()->update($access);

        connectionsSection()->call('revoke', $this->person->id, $this->client->id);

        refreshConnection($this->client, $tokens['refresh_token'])->assertBadRequest();
    })->with([
        'run out' => [['expires_at' => '2020-01-01 00:00:00']],
        'revoked' => [['revoked' => true]],
    ]);

    test('an approved device code stops too', function () {
        connectPerson($this->person, $this->client);
        (new DeviceCode)->forceFill([
            'id' => 'device', 'user_id' => $this->person->id, 'client_id' => $this->client->id, 'user_code' => 'ABCDEFGH',
            'scopes' => [], 'revoked' => false, 'user_approved_at' => now(), 'expires_at' => now()->addMinutes(10),
        ])->save();

        connectionsSection()->call('revoke', $this->person->id, $this->client->id);

        expect((bool) DB::table('oauth_device_codes')->value('revoked'))->toBeTrue();
    });

    test("other people's connections to the client, and the person's others, keep working", function () {
        $other = User::factory()->create();
        $zed = connectionClient('Zed');
        connectPerson($this->person, $this->client);
        $others = connectPerson($other, $this->client);
        $another = connectPerson($this->person, $zed);
        $program = app(CreateProgramToken::class)->handle(Program::factory()->create(['id' => $this->person->id]), 'Runner');

        connectionsSection()->call('revoke', $this->person->id, $this->client->id);

        expect(statusWithConnection($others['access_token']))->toBe(200)
            ->and(statusWithConnection($another['access_token']))->toBe(200)
            ->and(statusWithConnection($program))->toBe(200);
        refreshConnection($this->client, $others['refresh_token'])->assertOk();
        refreshConnection($zed, $another['refresh_token'])->assertOk();
    });

    test('the person can connect again', function () {
        connectPerson($this->person, $this->client);
        connectionsSection()->call('revoke', $this->person->id, $this->client->id);

        $tokens = connectPerson($this->person, $this->client);

        expect(statusWithConnection($tokens['access_token']))->toBe(200)
            ->and(app(ListConnections::class)->handle())->toHaveCount(1);
    });

    test('removing a person ends their connections, but not those of a program with the same id', function () {
        $tokens = connectPerson($this->person, $this->client);
        $program = app(CreateProgramToken::class)->handle(Program::factory()->create(['id' => $this->person->id]), 'Runner');

        app(RemovePerson::class)->handle($this->admin, $this->person);

        expect(statusWithConnection($tokens['access_token']))->toBe(401)
            ->and(statusWithConnection($program))->toBe(200);
        refreshConnection($this->client, $tokens['refresh_token'])->assertBadRequest();
    });
});

describe('what the browser can send', function () {
    test('a member, and an admin made one with the page open, are refused everything', function () {
        connectPerson($this->person, $this->client);
        $page = connectionsSection();
        $this->admin->forceFill(['role' => Role::Member])->save();
        $this->actingAs($this->admin->fresh());

        Livewire::test('admin-connections')->assertForbidden();
        (clone $page)->call('revoke', $this->person->id, $this->client->id)->assertForbidden();
        (clone $page)->call('$refresh')->assertForbidden();
        (clone $page)->dispatch('people-changed')->assertForbidden();

        expect(app(ListConnections::class)->handle())->toHaveCount(1);
    });

    test('only a connection that is listed can be revoked', function (Closure $arguments) {
        connectPerson($this->person, $this->client);

        connectionsSection()->call('revoke', ...$arguments->call($this))->assertOk()->assertNotDispatched('toast-show');

        expect(app(ListConnections::class)->handle())->toHaveCount(1);
    })->with([
        'nothing' => [fn (): array => []],
        'someone else' => [fn (): array => [$this->admin->id, $this->client->id]],
        'another client' => [fn (): array => [$this->person->id, 'another']],
        'no client' => [fn (): array => [$this->person->id, null]],
        'an array' => [fn (): array => [[$this->person->id], [$this->client->id]]],
        'the id as text' => [fn (): array => ["{$this->person->id}\0", $this->client->id]],
    ]);
});

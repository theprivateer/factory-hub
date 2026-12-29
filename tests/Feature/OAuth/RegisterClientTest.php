<?php

use App\Actions\Connections\ClearUnusedClients;
use App\Actions\Programs\CreateProgramToken;
use App\Models\Program;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;

test('an app on the computer, on any port, and Claude can register', function (string $address) {
    $answer = $this->postJson('/oauth/register', ['client_name' => 'Claude Code', 'redirect_uris' => [$address]])
        ->assertCreated()
        ->assertJsonPath('redirect_uris', [$address])
        ->assertJsonPath('token_endpoint_auth_method', 'none')
        ->assertJsonMissingPath('client_secret');

    $client = Client::query()->sole();
    expect($client->id)->toBe($answer->json('client_id'))
        ->and($client->name)->toBe('Claude Code')
        ->and($client->provider)->toBe('users')
        ->and($client->secret)->toBeNull()
        ->and($client->grant_types)->toBe(['authorization_code', 'refresh_token']);
})->with([
    'http://localhost:53682/callback',
    'http://localhost/callback',
    'http://127.0.0.1:53682/callback',
    'http://[::1]:53682/callback',
    'http://localhost:61000/another/path?next=1',
    'https://claude.ai/api/mcp/auth_callback',
]);

test("only Claude's documented address is allowed, not others on its site", function (string $address) {
    $claude = 'https://claude.ai/api/mcp/auth_callback';

    foreach ([[$address], [$claude, $address], [$address, $claude], ['http://localhost:53682/callback', $address]] as $addresses) {
        $this->postJson('/oauth/register', ['redirect_uris' => $addresses])
            ->assertBadRequest()
            ->assertJsonPath('error', 'invalid_redirect_uri');
    }

    expect(Client::query()->count())->toBe(0);
})->with([
    'claude.com' => 'https://claude.com/api/mcp/auth_callback',
    'the site itself' => 'https://claude.ai',
    'its front page' => 'https://claude.ai/',
    'another path' => 'https://claude.ai/callback',
    'a path below it' => 'https://claude.ai/api/mcp/auth_callback/more',
    'a path that starts the same' => 'https://claude.ai/api/mcp/auth_callback2',
    'a path that leads out of it' => 'https://claude.ai/api/mcp/auth_callback/../other',
    'a slash' => 'https://claude.ai/api/mcp/auth_callback/',
    'a query' => 'https://claude.ai/api/mcp/auth_callback?next=1',
    'an empty query' => 'https://claude.ai/api/mcp/auth_callback?',
    'a fragment' => 'https://claude.ai/api/mcp/auth_callback#next',
    'another port' => 'https://claude.ai:8443/api/mcp/auth_callback',
    'its own port, written out' => 'https://claude.ai:443/api/mcp/auth_callback',
    'a user' => 'https://someone@claude.ai/api/mcp/auth_callback',
    'a user and a password' => 'https://someone:secret@claude.ai/api/mcp/auth_callback',
    'capitals' => 'https://claude.ai/API/mcp/auth_callback',
    'not encrypted' => 'http://claude.ai/api/mcp/auth_callback',
    'a name below it' => 'https://www.claude.ai/api/mcp/auth_callback',
]);

test('several allowed addresses can register together', function () {
    $addresses = ['https://claude.ai/api/mcp/auth_callback', 'http://localhost:53682/callback'];

    $this->postJson('/oauth/register', ['redirect_uris' => $addresses])->assertCreated()->assertJsonPath('redirect_uris', $addresses);
});

test('anywhere else is refused', function (array $addresses) {
    $this->post('/oauth/register', ['client_name' => 'Claude Code', 'redirect_uris' => $addresses])
        ->assertBadRequest()
        ->assertJsonPath('error', 'invalid_redirect_uri');

    expect(Client::query()->count())->toBe(0);
})->with([
    'another site' => [['https://example.com/callback']],
    "one that starts with Claude's" => [['https://claude.ai.example.com/callback']],
    "one with Claude's as its user" => [['https://claude.ai@example.com/callback']],
    "Claude's, not encrypted" => [['http://claude.ai/callback']],
    "Claude's, on another port" => [['https://claude.ai:8443/callback']],
    'one that starts with localhost' => [['http://localhost.example.com/callback']],
    'a user on localhost' => [['http://someone@localhost:53682/callback']],
    'an encrypted localhost' => [['https://localhost:53682/callback']],
    'an address of its own kind' => [['claude://callback']],
    'a script' => [['javascript://localhost/%0Aalert(1)']],
    'a good one, then a bad one' => [['http://localhost:53682/callback', 'https://example.com/callback']],
    'none' => [[]],
]);

test('its name is made safe to read', function (?string $sent, string $kept) {
    expect(registeredClient(name: (string) $sent)->name)->toBe($kept);
})->with([
    'an ordinary one' => ['Claude Code', 'Claude Code'],
    'another script' => ['Приложение 日本語 é', 'Приложение 日本語 é'],
    'spaces, tabs and lines' => ["  Claude \t\n\u{2028}\u{A0} Code  ", 'Claude Code'],
    'control characters' => ["Cl\0au\x1Bde\u{85} Code", 'Claude Code'],
    'text turned around' => ["\u{202E}edoC\u{2066} edualC\u{200F}", 'edoC edualC'],
    'invisible characters' => ["Cl\u{200B}au\u{FEFF}de\u{3164}\u{2800}\u{E0041}\u{FE0F}\u{AD}", 'Claude'],
    'nothing but those' => ["\u{200B}\u{3164} \u{202E}", 'MCP client'],
    'a long one' => [str_repeat('é', 200), str_repeat('é', 60)],
]);

test('a name that is not text is refused, and one is made for a client that sends none', function () {
    $this->postJson('/oauth/register', ['client_name' => ['Claude'], 'redirect_uris' => ['http://localhost/callback']])->assertBadRequest();
    $this->post('/oauth/register', ['client_name' => "Claude \xFF", 'redirect_uris' => ['http://localhost/callback']])->assertCreated();
    $this->postJson('/oauth/register', ['redirect_uris' => ['http://localhost/callback']])->assertCreated();

    expect(Client::query()->pluck('name')->sort()->values()->all())->toBe(['Claude ?', 'localhost']);
});

test('one address can register 10 clients a minute, and everyone together 60 an hour', function () {
    $register = fn (string $from) => $this->withServerVariables(['REMOTE_ADDR' => $from])
        ->post('/oauth/register', ['redirect_uris' => ['http://localhost/callback']]);

    foreach (range(1, 10) as $time) {
        $register('192.0.2.1')->assertCreated();
    }
    $register('192.0.2.1')->assertTooManyRequests()->assertHeader('Content-Type', 'application/json');

    foreach (range(1, 50) as $other) {
        $register("198.51.100.{$other}")->assertCreated();
    }
    $register('203.0.113.1')->assertTooManyRequests();
    $this->travel(2)->minutes();
    $register('203.0.113.1')->assertTooManyRequests();
    expect(Client::query()->count())->toBe(60);

    $this->travel(1)->hours();
    $register('203.0.113.1')->assertCreated();
});

test('only clients that registered over a day ago and were never approved are deleted, once a day', function () {
    $clients = app(ClientRepository::class);
    $person = User::factory()->create();

    $unused = registeredClient(name: 'Unused');
    codeFor($person, registeredClient(name: 'Approved'));
    connectedTokens($person, $connected = registeredClient(name: 'Connected'));
    DB::table('oauth_auth_codes')->where('client_id', $connected->id)->delete();
    $clients->createPersonalAccessGrantClient('Hub people', 'users');
    app(CreateProgramToken::class)->handle(Program::factory()->create(), 'Runner');
    DB::table('oauth_access_tokens')->where('name', 'Runner')->delete();
    $clients->createAuthorizationCodeGrantClient('Made by hand', ['http://localhost/callback'], confidential: false);
    Client::query()->update(['created_at' => now()->subHours(25)]);
    registeredClient(name: 'New')->forceFill(['created_at' => now()->subHours(23)])->save();
    $kept = fn (): array => Client::query()->pluck('name')->sort()->values()->all();

    app(ClearUnusedClients::class)->handle();

    expect($kept())->toBe(['Approved', 'Connected', 'Hub people', 'Hub programs', 'Made by hand', 'New'])
        ->and($unused->fresh())->toBeNull();

    $scheduled = collect(app(Schedule::class)->events())->filter(fn (Event $event): bool => $event->description === 'clear-unused-clients');
    expect($scheduled)->toHaveCount(1)
        ->and($scheduled->first()->expression)->toBe('15 3 * * *');

    Client::query()->where('name', 'New')->update(['created_at' => now()->subHours(25)]);
    $scheduled->first()->run(app());
    expect($kept())->not->toContain('New')->toHaveCount(5);
});

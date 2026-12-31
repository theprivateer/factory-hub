<?php

use App\Actions\Connections\RevokeConnection;
use App\Actions\People\RemovePerson;
use App\Actions\Programs\CreateProgramToken;
use App\Http\Controllers\OAuth\IssueTokenController;
use App\Http\Middleware\AlwaysAskForApproval;
use App\Models\Program;
use App\Models\User;
use App\Notifications\SignInLink;
use Carbon\CarbonInterval;
use Dom\Element;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\AuthCode;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Passport;
use Laravel\Passport\PassportServiceProvider;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use Livewire\Livewire;

beforeEach(function () {
    $this->person = User::factory()->create(['name' => 'Ada Member', 'email' => 'ada@example.com']);
});

/**
 * What the work asks of Passport's tables, in order, and how many transactions deep.
 *
 * @return list<array{sql: string, depth: int}>
 */
function passportQueries(Closure $work): array
{
    $queries = [];
    $listening = true;
    DB::listen(function (QueryExecuted $query) use (&$queries, &$listening): void {
        if ($listening && str_contains($query->sql, '"oauth_')) {
            $queries[] = ['sql' => $query->sql, 'depth' => DB::transactionLevel()];
        }
    });

    $work();
    $listening = false;

    return $queries;
}

/**
 * Ask for a sign-in link, and give back the URL that was emailed.
 */
function linkEmailedTo(User $person): string
{
    Notification::fake();
    test()->post('/login', ['email' => $person->email])->assertRedirect('/login');

    return Notification::sent($person, SignInLink::class)->last()->url;
}

/**
 * Everything the page says, with its white space tidied.
 */
function approvalText(string $html): string
{
    return trim(preg_replace('/\s+/', ' ', issueDocument($html)->querySelector('main')->textContent));
}

describe('the whole flow', function () {
    test('a client finds the sign-in, registers, is approved, connects and refreshes', function () {
        $challenge = askHub(null, 'initialize')->assertUnauthorized()->headers->get('WWW-Authenticate');
        preg_match('/resource_metadata="([^"]+)"/', $challenge, $metadata);
        $resource = $this->getJson($metadata[1])->assertOk()->assertJsonPath('resource', url('/mcp'))->json();
        $server = $this->getJson($resource['authorization_servers'][0].'/.well-known/oauth-authorization-server')->assertOk()
            ->assertJsonPath('code_challenge_methods_supported', ['S256'])
            ->assertJsonPath('scopes_supported', ['mcp:use'])
            ->json();
        expect($server['registration_endpoint'])->toBe(url('/oauth/register'))
            ->and($server['authorization_endpoint'])->toBe(url('/oauth/authorize'))
            ->and($server['token_endpoint'])->toBe(url('/oauth/token'));

        $client = registeredClient();
        $first = connectedTokens($this->person, $client);

        askHub($first['access_token'], 'initialize', [
            'protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'Claude Code', 'version' => '1'],
        ])->assertOk()->assertJsonPath('result.serverInfo.name', 'Hub');
        askHub($first['access_token'], 'tools/list')->assertOk()->assertJsonPath('result.tools.0.name', 'whoami');
        askHubWhoIAm($first['access_token'])->assertOk()
            ->assertJsonPath('result.structuredContent', ['type' => 'person', 'name' => 'Ada Member', 'email' => 'ada@example.com']);

        $second = swapRefreshToken($client, $first['refresh_token'])->assertOk()->json();
        askHub($first['access_token'], 'ping')->assertUnauthorized();
        askHubWhoIAm($second['access_token'])->assertOk()->assertJsonPath('result.structuredContent.email', 'ada@example.com');
    });

    test('a client that asks for no scope can use Hub, and one that asks for everything cannot', function () {
        $client = registeredClient();
        $connect = fn (string $scope): string => swapCode($client, codeFor($this->person, $client, changes: ['scope' => $scope]))
            ->assertOk()->json('access_token');

        askHub($connect(''), 'ping')->assertOk();
        askHub($connect('*'), 'ping')->assertForbidden();
    });

    test('an access token lasts a day, and a refresh token 90 days', function () {
        $tokens = connectedTokens($this->person, registeredClient());

        expect($tokens['expires_in'])->toBeBetween(86390, 86400)
            ->and(now()->addDays(90)->diffInSeconds(RefreshToken::query()->sole()->expires_at, absolute: true))->toBeLessThan(10);
    });
});

describe('where the client goes back to', function () {
    test('an app on localhost can use another port, and must swap its code with the same one', function (string $address) {
        $client = registeredClient('http://localhost:53682/callback');

        $code = codeFor($this->person, $client, $address);

        swapCode($client, $code)->assertStatus($address === 'http://localhost:53682/callback' ? 200 : 400);
        if ($address !== 'http://localhost:53682/callback') {
            expect(Token::query()->count())->toBe(0);
            $token = swapCode($client, $code, ['redirect_uri' => $address])->assertOk()->json('access_token');
            askHubWhoIAm($token)->assertOk()->assertJsonPath('result.structuredContent.email', 'ada@example.com');
        }
    })->with([
        'http://localhost:53682/callback',
        'http://localhost:61000/callback',
        'http://localhost:65535/callback',
        'http://localhost/callback',
    ]);

    test('the package still allows another port for the number itself', function () {
        $client = registeredClient('http://127.0.0.1:53682/callback');

        $code = codeFor($this->person, $client, 'http://127.0.0.1:61000/callback');

        swapCode($client, $code, ['redirect_uri' => 'http://127.0.0.1:61000/callback'])->assertOk();
    });

    test('any other difference is refused, without going there', function (string $registered, string $address) {
        $client = registeredClient($registered);
        asANewRequest();

        $this->actingAs($this->person)->get(approvalUrl($client, ['redirect_uri' => $address]))
            ->assertUnauthorized()
            ->assertJsonPath('error', 'invalid_client')
            ->assertHeaderMissing('Location');

        expect(session()->has('authRequest'))->toBeFalse();
    })->with(fn (): array => [
        ...array_map(fn (string $address): array => ['http://localhost:53682/callback', $address], [
            'another path' => 'http://localhost:61000/other',
            'a longer path' => 'http://localhost:61000/callback/more',
            'a slash' => 'http://localhost:61000/callback/',
            'no path' => 'http://localhost:61000',
            'a query' => 'http://localhost:61000/callback?next=1',
            'a fragment' => 'http://localhost:61000/callback#next',
            'encrypted' => 'https://localhost:61000/callback',
            'encrypted, on the same port' => 'https://localhost:53682/callback',
            'a host that starts the same' => 'http://localhost.example.com:61000/callback',
            'a host after the port' => 'http://localhost:61000.example.com/callback',
            'a host that ends the same' => 'http://example.localhost:61000/callback',
            'a user' => 'http://someone@localhost:61000/callback',
            'a user and a password' => 'http://someone:secret@localhost:61000/callback',
            'localhost as the user' => 'http://localhost:61000@example.com/callback',
            'a backslash' => 'http://localhost\\@example.com/callback',
            'capitals' => 'http://LOCALHOST:61000/callback',
            'the number of this computer' => 'http://127.0.0.1:61000/callback',
            'port 0' => 'http://localhost:0/callback',
            'a port there is not' => 'http://localhost:65536/callback',
            'an empty port' => 'http://localhost:/callback',
            'a new line' => "http://localhost:61000/callback\n.example.com",
        ]),
        'Claude on another port' => ['https://claude.ai/api/mcp/auth_callback', 'https://claude.ai:8443/api/mcp/auth_callback'],
        'Claude, for an app on the computer' => ['https://claude.ai/api/mcp/auth_callback', 'http://localhost:61000/api/mcp/auth_callback'],
    ]);

    /**
     * Hub sets the grant up itself, so that it can be its own. This fails if Passport starts setting it up differently.
     */
    test("the grant is set up as Passport's own", function () {
        $provider = new PassportServiceProvider(app());
        $passports = (fn (): AuthCodeGrant => $this->makeAuthCodeGrant())->call($provider);
        $hubs = (fn (): AuthCodeGrant => $this->enabledGrantTypes['authorization_code'])->call(app(AuthorizationServer::class));
        $settings = fn (AuthCodeGrant $grant): array => array_map(fn (mixed $value): mixed => match (true) {
            $value instanceof DateInterval => $value->format('%y %m %d %h %i %s'),
            is_object($value) => $value::class,
            is_array($value) => array_map(fn (mixed $item): string => get_debug_type($item), $value),
            default => $value,
        }, (array) $grant);
        // What's still empty here, such as the key, comes from the server for every grant.
        $expected = array_filter($settings($passports), fn (mixed $value): bool => $value !== null);

        expect($passports::class)->toBe(AuthCodeGrant::class)
            ->and(count($expected))->toBeGreaterThan(4)
            ->and(array_intersect_key($settings($hubs), $expected))->toEqual($expected);
    });
});

describe('the routes', function () {
    test("only these are under /oauth, and the pages for people are the package's own", function () {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RegisteredRoute $route): bool => str_starts_with($route->uri(), 'oauth'))
            ->map(fn (RegisteredRoute $route): string => implode('|', $route->methods())." {$route->uri()} {$route->getName()}")
            ->sort()->values()->all();

        expect($routes)->toBe([
            'DELETE oauth/authorize passport.authorizations.deny',
            'GET|HEAD oauth/authorize passport.authorizations.authorize',
            'POST oauth/authorize passport.authorizations.approve',
            'POST oauth/register mcp.oauth.register',
            'POST oauth/token passport.token',
        ]);

        $this->post('/oauth/token/refresh')->assertNotFound();
        $this->get('/oauth/device')->assertNotFound();
        $this->post('/oauth/device/code')->assertNotFound();
    });

    /**
     * routes/ai.php lists Passport's routes itself, so this fails if Passport adds one or changes how one is reached.
     */
    test("they match Passport's own list, apart from what Hub changes", function () {
        $describe = fn (string $name): array => [
            'uri' => Route::getRoutes()->getByName($name)?->uri(),
            'methods' => Route::getRoutes()->getByName($name)?->methods(),
            'action' => ltrim((string) Route::getRoutes()->getByName($name)?->getActionName(), '\\'),
            'middleware' => Route::getRoutes()->getByName($name)?->gatherMiddleware(),
        ];
        $names = ['passport.token', 'passport.authorizations.authorize', 'passport.authorizations.approve', 'passport.authorizations.deny'];
        $hubs = array_combine($names, array_map($describe, $names));

        // What Hub changes: the lock, the limit written out in full, and asking every time.
        expect($hubs['passport.token']['action'])->toBe(IssueTokenController::class.'@issueToken')
            ->and($hubs['passport.token']['middleware'])->toBe(['throttle:60,1'])
            ->and($hubs['passport.authorizations.authorize']['middleware'])->toBe(['web', AlwaysAskForApproval::class]);
        $hubs['passport.token'] = [...$hubs['passport.token'], 'action' => AccessTokenController::class.'@issueToken', 'middleware' => ['throttle']];
        $hubs['passport.authorizations.authorize']['middleware'] = ['web'];

        Passport::$registersRoutes = true;
        (new PassportServiceProvider(app()))->boot();
        Route::getRoutes()->refreshNameLookups();

        expect(array_combine($names, array_map($describe, $names)))->toBe($hubs);
        $listed = collect(Route::getRoutes()->getRoutes())->map(fn (RegisteredRoute $route): ?string => $route->getName())
            ->filter(fn (?string $name): bool => str_starts_with((string) $name, 'passport.'))->sort()->values()->all();
        expect($listed)->toBe(collect([...$names, 'passport.token.refresh'])->sort()->values()->all());
    });

    test('every other way to get a token is refused', function () {
        app(CreateProgramToken::class)->handle(Program::factory()->create(), 'Runner');
        $programs = Client::query()->where('name', 'Hub programs')->sole();
        $programs->forceFill(['secret' => 'a-known-secret'])->save();
        $client = registeredClient();
        $before = Token::query()->count();

        $ask = fn (array $values) => $this->post('/oauth/token', ['client_id' => $client->id, ...$values]);
        $ask(['grant_type' => 'password', 'username' => 'ada@example.com', 'password' => ''])->assertBadRequest()->assertJsonPath('error', 'unsupported_grant_type');
        $ask(['grant_type' => 'urn:ietf:params:oauth:grant-type:device_code', 'device_code' => 'x'])->assertBadRequest()->assertJsonPath('error', 'unsupported_grant_type');
        $ask(['grant_type' => 'personal_access', 'user_id' => $this->person->id])->assertBadRequest()->assertJsonPath('error', 'unsupported_grant_type');
        $ask(['grant_type' => 'client_credentials'])->assertBadRequest()->assertJsonPath('error', 'unauthorized_client');
        $ask(['grant_type' => 'client_credentials', 'client_id' => $programs->id, 'client_secret' => 'a-known-secret'])->assertBadRequest()->assertJsonPath('error', 'unauthorized_client');
        $ask([])->assertBadRequest();

        expect(Token::query()->count())->toBe($before);
    });

    test('a client has to prove a code is its own', function () {
        $client = registeredClient();
        $this->actingAs($this->person);

        $this->get(approvalUrl($client, ['code_challenge' => null, 'code_challenge_method' => null]))
            ->assertBadRequest()->assertJsonPath('error', 'invalid_request');
        $this->get(approvalUrl($client, ['response_type' => 'token']))->assertBadRequest();

        $code = codeFor($this->person, $client);
        swapCode($client, $code, ['code_verifier' => str_repeat('wrong', 10)])->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        swapCode($client, $code, ['code_verifier' => null])->assertBadRequest();
        swapCode(registeredClient(), $code)->assertBadRequest();
        expect(Token::query()->count())->toBe(0);
    });

    test('its proof has to be made with S256', function (string|array|null $method, bool $allowed) {
        $client = registeredClient();
        // What a client would send for either method, so that only the method can be what's refused.
        $challenges = [[], ['code_challenge' => MCP_VERIFIER]];

        foreach ($challenges as $challenge) {
            asANewRequest();
            $answer = $this->actingAs($this->person)->get(approvalUrl($client, ['code_challenge_method' => $method, ...$challenge]));

            if ($allowed) {
                $answer->assertOk();
            } else {
                $answer->assertBadRequest()->assertJsonPath('error', 'invalid_request')->assertHeaderMissing('Location');
                expect(session()->has('authRequest'))->toBeFalse();
            }
        }
    })->with([
        'S256' => ['S256', true],
        'plain' => ['plain', false],
        'none, which would mean plain' => [null, false],
        'an empty one' => ['', false],
        'lower case' => ['s256', false],
        'a list' => [['S256'], false],
        'one there is not' => ['S512', false],
    ]);
});

describe('the approval page', function () {
    test('it says which app, who as, what it can do and where the person goes back to', function (string $address, string $goesTo) {
        $html = $this->actingAs($this->person)->get(approvalUrl(registeredClient($address)))->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->getContent();

        expect(shownTexts($html, 'h1'))->toBe(['Connect Claude Code to Hub?'])
            ->and(approvalText($html))->toBe(implode(' ', [
                'Connect Claude Code to Hub?',
                'Claude Code is asking to use Hub as you, Ada Member (ada@example.com).',
                'It will be able to see everything you can, and to create and change issues, initiatives and comments, and to upload files. Hub records what it does under your name.',
                $goesTo,
                "The app chose its own name. Connect it only if you've just asked it to.",
                'Cancel Connect',
            ]));
    })->with([
        ['http://localhost:53682/callback', "You'll go back to an app on this computer (localhost:53682)."],
        ['http://127.0.0.1/callback', "You'll go back to an app on this computer (127.0.0.1)."],
        ['http://[::1]:53682/callback', "You'll go back to an app on this computer ([::1]:53682)."],
        ['https://claude.ai/api/mcp/auth_callback', "You'll go back to claude.ai."],
    ]);

    test('it tells an admin that the app can also add people', function () {
        $admin = User::factory()->admin()->create();

        expect(approvalText($this->actingAs($admin)->get(approvalUrl(registeredClient()))->assertOk()->getContent()))
            ->toContain("Hub records what it does under your name. You're an admin, so it can also add people to Hub, who can then sign in. You'll go back to");
    });

    test('it names the port that was asked for, and the only address when none was', function () {
        $client = registeredClient('http://localhost:53682/callback');
        $this->actingAs($this->person);

        expect(approvalText($this->get(approvalUrl($client, ['redirect_uri' => 'http://localhost:61000/callback']))->getContent()))->toContain('(localhost:61000)')
            ->and(approvalText($this->get(approvalUrl($client, ['redirect_uri' => null]))->getContent()))->toContain('(localhost:53682)');
    });

    test('its buttons are ordinary ones in forms, Cancel first', function () {
        $html = $this->actingAs($this->person)->get(approvalUrl(registeredClient()))->getContent();
        $buttons = iterator_to_array(issueDocument($html)->querySelectorAll('main button, main a, main input:not([type="hidden"])'), false);

        expect(array_map(fn (Element $button): string => trim($button->textContent), $buttons))->toBe(['Cancel', 'Connect'])
            ->and(array_map(fn (Element $button): ?string => $button->getAttribute('type'), $buttons))->toBe(['submit', 'submit'])
            ->and(array_filter($buttons, fn (Element $button): bool => $button->hasAttribute('tabindex') || $button->hasAttribute('autofocus')))->toBe([]);
    });

    test('a hostile name is only text', function () {
        $client = registeredClient(name: '<script>alert(1)</script>"><img src=x>');

        $this->actingAs($this->person)->get(approvalUrl($client))->assertOk()
            ->assertSee('<script>alert(1)</script>"><img src=x>')
            ->assertDontSee('<script>alert(1)</script>', escape: false)
            ->assertDontSee('<img src=x>', escape: false);
    });

    test('it always shows, and nobody is signed out, whatever the client asks for', function (string $prompt, bool $connected) {
        $client = registeredClient();
        if ($connected) {
            connectedTokens($this->person, $client);
        }
        $this->person->forceFill(['remember_token' => 'the-remember-token'])->save();
        $codes = AuthCode::query()->count();
        asANewRequest();

        $html = $this->actingAs($this->person)->get(approvalUrl($client).$prompt)->assertOk()->getContent();

        expect(shownTexts($html, 'h1'))->toBe(['Connect Claude Code to Hub?'])
            ->and(AuthCode::query()->count())->toBe($codes)
            ->and($this->person->fresh()->remember_token)->toBe('the-remember-token');
        $this->assertAuthenticatedAs($this->person);
    })->with([
        'nothing' => '',
        'an empty one' => '&prompt=',
        'none' => '&prompt=none',
        'login' => '&prompt=login',
        'consent' => '&prompt=consent',
        'two in one' => '&prompt=login+none',
        'twice' => '&prompt=consent&prompt=none',
        'twice, with login' => '&prompt=none&prompt=login',
        'a list of none' => '&prompt[]=none',
        'a list of login' => '&prompt[]=login',
        'a list in a list' => '&prompt[a][b]=none',
        'capitals' => '&PROMPT=none&Prompt=login',
    ])->with(['for a new client' => false, 'when already connected' => true]);

    test('a prompt in a JSON body changes nothing', function () {
        $client = registeredClient();
        connectedTokens($this->person, $client);
        asANewRequest();

        $this->actingAs($this->person)
            ->call('GET', approvalUrl($client), server: ['CONTENT_TYPE' => 'application/json'], content: '{"prompt":"none"}')
            ->assertOk()->assertSee('is asking to use Hub as you');
    });

    test('Cancel goes back without a code', function () {
        $client = registeredClient();
        $page = $this->actingAs($this->person)->get(approvalUrl($client));
        $form = issueDocument($page->getContent())->querySelector('form');
        $values = [];
        foreach ($form->querySelectorAll('input') as $input) {
            $values[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        $goesTo = $this->post($form->getAttribute('action'), $values)->assertRedirect()->headers->get('Location');

        parse_str(parse_url($goesTo, PHP_URL_QUERY), $query);
        expect($values['_method'])->toBe('DELETE')
            ->and($goesTo)->toStartWith('http://localhost:53682/callback?')
            ->and($query['error'])->toBe('access_denied')
            ->and($query['state'])->toBe('the-state')
            ->and($query)->not->toHaveKey('code')
            ->and(AuthCode::query()->count())->toBe(0);
    });

    test('an approval that did not come from the page is refused', function (array $values) {
        $this->actingAs($this->person)->get(approvalUrl(registeredClient()))->assertOk();

        $this->post('/oauth/authorize', $values)->assertForbidden();

        expect(AuthCode::query()->count())->toBe(0);
    })->with([
        'no token' => [[]],
        'a wrong one' => [['auth_token' => 'wrong']],
        'a list' => [['auth_token' => ['wrong']]],
    ]);

    test('Back asks for a new page, whose buttons work', function () {
        $url = approvalUrl(registeredClient());
        $token = fn (string $html): string => issueDocument($html)->querySelector('input[name="auth_token"]')->getAttribute('value');

        $first = $this->actingAs($this->person)->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->post('/oauth/authorize', ['auth_token' => $token($first->getContent())])->assertRedirect();
        $again = $this->get($url)->assertOk();

        $this->post('/oauth/authorize', ['auth_token' => $token($again->getContent())])->assertRedirect();
    });

    /**
     * Why the page ignores a second press, which tests/js/send-once.test.js covers.
     */
    test('approving twice gives one code, and then an error', function () {
        $client = registeredClient();
        $html = $this->actingAs($this->person)->get(approvalUrl($client))->assertOk()->getContent();
        $page = issueDocument($html);
        $approve = fn () => $this->post('/oauth/authorize', ['auth_token' => $page->querySelector('input[name="auth_token"]')->getAttribute('value')]);

        $goesTo = $approve()->assertRedirect()->headers->get('Location');
        $approve()->assertForbidden()->assertHeaderMissing('Location');

        parse_str((string) parse_url($goesTo, PHP_URL_QUERY), $query);
        expect(AuthCode::query()->count())->toBe(1)
            ->and($page->querySelectorAll('[data-send-once] form')->length)->toBe(2);
        swapCode($client, $query['code'])->assertOk();
    });

    test('nobody signed out can approve or cancel', function () {
        $this->post('/oauth/authorize', ['auth_token' => 'x'])->assertRedirect('/login');
        $this->delete('/oauth/authorize', ['auth_token' => 'x'])->assertRedirect('/login');
    });
});

describe('signing in on the way', function () {
    test('the emailed link leads back to the approval page', function (string $prompt) {
        $url = approvalUrl(registeredClient()).$prompt;

        $this->get($url)->assertRedirect('/login');
        $goesTo = $this->get(linkEmailedTo($this->person))->assertRedirect()->headers->get('Location');
        asANewRequest();

        parse_str(parse_url($goesTo, PHP_URL_QUERY), $back);
        parse_str(parse_url($url, PHP_URL_QUERY), $asked);
        ksort($back);
        ksort($asked);
        expect($back)->toBe($asked)
            ->and(parse_url($goesTo, PHP_URL_PATH))->toBe('/oauth/authorize');
        $this->get($goesTo)->assertOk()->assertSee('is asking to use Hub as you');
        $this->assertAuthenticatedAs($this->person);
    })->with(['nothing asked for' => '', 'login' => '&prompt=login', 'none' => '&prompt=none', 'a list' => '&prompt[]=login']);

    test('in another browser the link signs in there, and leads to Hub', function () {
        $this->get(approvalUrl(registeredClient()))->assertRedirect('/login');
        $link = linkEmailedTo($this->person);
        asANewRequest();
        $this->flushSession();

        $this->get($link)->assertRedirect('/');
    });

    test('a remembered person sees the page, and stays remembered', function (string $prompt) {
        $cookie = $this->get(linkEmailedTo($this->person))->getCookie(Auth::guard()->getRecallerName())->getValue();
        $rememberToken = $this->person->fresh()->remember_token;
        $url = approvalUrl(registeredClient()).$prompt;
        asANewRequest();
        $this->flushSession();
        Cookie::flushQueuedCookies();
        $this->assertGuest();
        asANewRequest();

        $this->withCookie(Auth::guard()->getRecallerName(), $cookie)->get($url)->assertOk()->assertSee('is asking to use Hub as you');

        $this->assertAuthenticatedAs($this->person);
        expect($this->person->fresh()->remember_token)->toBe($rememberToken)->not->toBeNull();
    })->with(['nothing asked for' => '', 'login' => '&prompt=login']);
});

describe('refreshing', function () {
    test('a refresh token that no longer works gets invalid_grant, so that the client asks the person again', function (Closure $spoil) {
        $client = registeredClient();
        $spoil->call($this, $client);
        $tokens = $this->tokens ?? connectedTokens($this->person, $client);

        $answer = null;
        $queries = passportQueries(function () use ($client, $tokens, &$answer): void {
            $answer = swapRefreshToken($client, $tokens['refresh_token']);
        });

        $answer->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        // Refusing changes nothing, so the transaction it's in has no revocation to undo.
        expect(array_filter(array_column($queries, 'sql'), fn (string $sql): bool => ! str_starts_with($sql, 'select')))->toBe([]);
    })->with([
        'revoked' => [function (Client $client): void {
            $this->tokens = connectedTokens($this->person, $client);
            app(RevokeConnection::class)->handle($this->person, $client->id);
        }],
        'already used' => [function (Client $client): void {
            $this->tokens = connectedTokens($this->person, $client);
            swapRefreshToken($client, $this->tokens['refresh_token'])->assertOk();
        }],
        'out of date' => [function (): void {
            Passport::refreshTokensExpireIn(CarbonInterval::minutes(-1));
        }],
        'made up' => [function (): void {
            $this->tokens = ['refresh_token' => 'not-a-real-token'];
        }],
    ]);

    test('using a refresh token twice leaves the newer connection working', function () {
        $client = registeredClient();
        $first = connectedTokens($this->person, $client);
        $second = swapRefreshToken($client, $first['refresh_token'])->json();

        swapRefreshToken($client, $first['refresh_token'])->assertBadRequest();

        askHub($second['access_token'], 'ping')->assertOk();
        swapRefreshToken($client, $second['refresh_token'])->assertOk();
    });

    test('a code works once, and using it again changes nothing', function () {
        $client = registeredClient();
        $code = codeFor($this->person, $client);
        $tokens = swapCode($client, $code)->assertOk()->json();

        $queries = passportQueries(fn () => swapCode($client, $code)->assertBadRequest()->assertJsonPath('error', 'invalid_grant'));

        expect(array_filter(array_column($queries, 'sql'), fn (string $sql): bool => ! str_starts_with($sql, 'select')))->toBe([])
            ->and(Token::query()->count())->toBe(1);
        askHub($tokens['access_token'], 'ping')->assertOk();
    });
});

/**
 * The tests have one database connection, so these show the order of the locks, not one request waiting for another.
 */
describe('the locks', function () {
    test('new tokens are made with the client locked before anything is looked up', function (Closure $swap) {
        $client = registeredClient();
        $swap = $swap->call($this, $client);
        $outside = DB::transactionLevel();

        $queries = passportQueries(fn () => $swap()->assertOk());

        expect($queries[0]['sql'])->toContain('"oauth_clients"', 'for update')
            ->and(array_filter($queries, fn (array $query): bool => $query['depth'] <= $outside))->toBe([])
            ->and(implode("\n", array_column($queries, 'sql')))->toContain('insert into "oauth_access_tokens"', 'insert into "oauth_refresh_tokens"');
    })->with([
        'from a code' => [function (Client $client): Closure {
            $code = codeFor($this->person, $client);

            return fn () => swapCode($client, $code);
        }],
        'from a refresh token' => [function (Client $client): Closure {
            $tokens = connectedTokens($this->person, $client);

            return fn () => swapRefreshToken($client, $tokens['refresh_token']);
        }],
        'with the client in the header' => [function (Client $client): Closure {
            $tokens = connectedTokens($this->person, $client);

            return function () use ($client, $tokens) {
                asANewRequest();

                return $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']], [
                    'Authorization' => 'Basic '.base64_encode("{$client->id}:"),
                ]);
            };
        }],
        'with spaces around the client' => [function (Client $client): Closure {
            $tokens = connectedTokens($this->person, $client);

            return fn () => swapRefreshToken($client, $tokens['refresh_token'], ['client_id' => " {$client->id} "]);
        }],
    ]);

    test('ending connections locks their clients, in order, before anything changes', function (Closure $end) {
        $clients = [registeredClient(), registeredClient(), registeredClient(), registeredClient()];
        connectedTokens($this->person, $clients[0]);
        connectedTokens($this->person, $clients[1]);
        codeFor($this->person, $clients[2]);
        $outside = DB::transactionLevel();

        $queries = passportQueries(fn () => $end->call($this, $clients));

        expect($queries[0]['sql'])->toContain('from "oauth_clients"', 'order by "id" asc for update')
            ->and($queries[0]['depth'])->toBeGreaterThan($outside)
            ->and($queries[1]['sql'])->toStartWith('update "oauth_refresh_tokens"')
            ->and($queries[1]['depth'])->toBe($queries[0]['depth']);
    })->with([
        'one' => [fn (array $clients) => app(RevokeConnection::class)->handle($this->person, $clients[0]->id)],
        'all of them' => [fn () => app(RevokeConnection::class)->everything($this->person)],
        'by removing the person' => [fn () => app(RemovePerson::class)->handle(User::factory()->admin()->create(), $this->person)],
    ]);

    test('ending connections locks only the clients the person has used, with a token or a code', function () {
        [$connected, $approved, $others] = [registeredClient(), registeredClient(), registeredClient()];
        connectedTokens($this->person, $connected);
        codeFor($this->person, $approved);
        connectedTokens(User::factory()->create(), $others);
        $locked = null;
        DB::listen(function (QueryExecuted $query) use (&$locked): void {
            if (str_contains($query->sql, 'for update')) {
                $sql = str_replace(' for update', '', $query->sql);
                $locked ??= [$sql, $query->bindings];
            }
        });

        app(RevokeConnection::class)->everything($this->person);

        expect(array_column(DB::select(...$locked), 'id'))->toBe(collect([$connected->id, $approved->id])->sort()->values()->all());
    });

    test('a client id that is not one is refused', function (mixed $id, int $status) {
        $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => 'x', 'client_id' => $id])
            ->assertStatus($status)
            ->assertHeader('Content-Type', 'application/json');
        $this->actingAs($this->person)->get('/oauth/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => $id]))
            ->assertStatus($status);
    })->with([
        'text' => ['not-a-uuid', 401],
        'a number' => ['1', 401],
        'a UUID with more after it' => ['0199f0a0-0000-7000-8000-000000000000 or 1=1', 401],
        'a UUID nobody has' => ['0199f0a0-0000-7000-8000-000000000000', 401],
        'a null byte' => ["a\0b", 401],
        'one that looks sealed' => ['passport_sc_abc', 401],
        'a list' => [['x'], 400],
        'nothing' => ['', 400],
    ]);

    test('a client id in the header that is not one is refused', function () {
        $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => 'x'], ['Authorization' => 'Basic '.base64_encode('not-a-uuid:secret')])
            ->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
    });

    test('a failure part of the way leaves everything as it was, and tells nobody the secrets', function (string $kind, bool $debug) {
        config(['app.debug' => $debug]);
        $client = registeredClient();
        $code = codeFor($this->person, $client);
        $tokens = $kind === 'refresh' ? swapCode($client, $code)->json() : [];
        $rows = fn (): array => array_map(
            fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            ['oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_auth_codes'],
        );
        $before = $rows();
        $logged = '';
        Event::listen(function (MessageLogged $message) use (&$logged): void {
            $logged .= $message->message.($message->context['exception'] ?? '');
        });
        $failing = true;
        RefreshToken::creating(function () use (&$failing): void {
            // The access token is saved by now.
            expect(Token::query()->where('revoked', false)->exists())->toBeTrue();

            // What Postgres would refuse.
            if ($failing) {
                DB::table('oauth_refresh_tokens')->insert(['id' => null]);
            }
        });
        $swap = fn () => $kind === 'refresh' ? swapRefreshToken($client, $tokens['refresh_token']) : swapCode($client, $code);

        $answer = $swap()->assertServerError()->assertHeader('Content-Type', 'application/json');

        expect($rows())->toBe($before)
            ->and($logged)->toContain('oauth_refresh_tokens');
        foreach ([$code, MCP_VERIFIER, ...array_filter([$tokens['access_token'] ?? null, $tokens['refresh_token'] ?? null])] as $secret) {
            expect($logged)->not->toContain($secret)
                ->and($answer->getContent())->not->toContain($secret);
        }

        $failing = false;
        $swap()->assertOk();
    })->with(['code', 'refresh'])->with(['as on the server' => false, 'as in development' => true]);
});

describe('ending a connection', function () {
    test('Revoke in Admin stops both tokens and an unused code at once', function () {
        $client = registeredClient();
        $tokens = connectedTokens($this->person, $client);
        $code = codeFor($this->person, $client);
        askHub($tokens['access_token'], 'ping')->assertOk();
        asANewRequest();

        $this->actingAs(User::factory()->admin()->create());
        Livewire::test('admin-connections')->assertSee('Claude Code')->call('revoke', $this->person->id, $client->id);

        askHub($tokens['access_token'], 'ping')->assertUnauthorized();
        swapRefreshToken($client, $tokens['refresh_token'])->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        swapCode($client, $code)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
    });

    test('so does removing the person, though not for a program with the same id', function () {
        $client = registeredClient();
        $tokens = connectedTokens($this->person, $client);
        $program = app(CreateProgramToken::class)->handle(Program::factory()->create(['id' => $this->person->id]), 'Runner');

        app(RemovePerson::class)->handle(User::factory()->admin()->create(), $this->person);

        askHub($tokens['access_token'], 'ping')->assertUnauthorized();
        swapRefreshToken($client, $tokens['refresh_token'])->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        askHub($program, 'ping')->assertOk();
    });

    test('signing out of the website leaves a connection working', function () {
        $tokens = connectedTokens($this->person, registeredClient());
        asANewRequest();
        $this->actingAs($this->person)->post('/logout')->assertRedirect('/login');

        askHub($tokens['access_token'], 'ping')->assertOk();
    });

    test('a code approved as the person is removed gets a token for nobody', function () {
        $client = registeredClient();
        $code = codeFor($this->person, $client);
        $this->person->delete();
        // A program must not pass for them.
        Program::factory()->create(['id' => $this->person->id]);

        $token = swapCode($client, $code)->assertOk()->json('access_token');

        askHub($token, 'ping')->assertUnauthorized();
    });

    test('a client with no provider is still never taken for a program', function () {
        $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Made by hand', ['http://localhost/callback'], confidential: false);
        $tokens = connectedTokens($this->person, $client);
        Program::factory()->create(['id' => $this->person->id]);
        $this->person->delete();

        askHub($tokens['access_token'], 'ping')->assertUnauthorized();
    });
});

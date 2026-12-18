<?php

use App\Actions\Programs\CreateProgramToken;
use App\Actions\Programs\RevokeProgramToken;
use App\Models\Program;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\PersonalAccessTokenFactory;
use Laravel\Passport\Token;
use Tests\Fixtures\Mcp\WhoAmIServer;

beforeEach(function () {
    Route::middleware('token-auth')->get('/test-api/whoami', function (Request $request) {
        $actor = $request->user();

        return $actor instanceof Model
            ? ['type' => $actor->getMorphClass(), 'id' => $actor->getKey(), 'name' => $actor->getAttribute('name')]
            : ['type' => null];
    });

    Mcp::web('/test-mcp', WhoAmIServer::class)->middleware('token-auth');
});

/**
 * Calls the stand-in HTTP API with a bearer token, as a fresh request would.
 */
function apiCall(?string $token): TestResponse
{
    auth()->forgetGuards();

    $request = $token === null ? test() : test()->withToken($token);

    return $request->getJson('/test-api/whoami');
}

/**
 * Calls the stand-in MCP server's whoami tool with a bearer token, as a fresh request would.
 */
function mcpCall(?string $token): TestResponse
{
    auth()->forgetGuards();

    $request = $token === null ? test() : test()->withToken($token);

    return $request->postJson('/test-mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'whoami', 'arguments' => []],
    ]);
}

/**
 * The stored row for a program's token with this name.
 */
function storedToken(Program|User $owner, string $name): Token
{
    return Token::query()->where('user_id', $owner->getKey())->where('name', $name)->sole();
}

test("a program's token authenticates an HTTP call as that program", function () {
    $program = Program::factory()->create(['name' => 'Factory']);
    $token = app(CreateProgramToken::class)->handle($program, 'Mac mini runner');

    apiCall($token)->assertOk()->assertExactJson(['type' => 'program', 'id' => $program->id, 'name' => 'Factory']);
});

test("a program's token authenticates an MCP call as that program", function () {
    $program = Program::factory()->create(['name' => 'Capture processor']);
    $token = app(CreateProgramToken::class)->handle($program, 'Runner');

    mcpCall($token)->assertOk()
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent', ['type' => 'program', 'id' => $program->id, 'name' => 'Capture processor']);
});

test('a call with no token, or a made-up one, is refused', function () {
    apiCall(null)->assertUnauthorized();
    apiCall('not-a-real-token')->assertUnauthorized();
    mcpCall(null)->assertUnauthorized();
    mcpCall('not-a-real-token')->assertUnauthorized();
});

test('a revoked token stops working at once, and the other tokens keep working', function () {
    $program = Program::factory()->create();
    $revoked = app(CreateProgramToken::class)->handle($program, 'Old runner');
    $kept = app(CreateProgramToken::class)->handle($program, 'New runner');

    apiCall($revoked)->assertOk();
    mcpCall($revoked)->assertOk()->assertJsonPath('result.structuredContent.id', $program->id);

    app(RevokeProgramToken::class)->handle($program, 'Old runner');

    apiCall($revoked)->assertUnauthorized();
    mcpCall($revoked)->assertUnauthorized();
    apiCall($kept)->assertOk()->assertJsonPath('id', $program->id);
});

test('each use of a token is recorded, without touching when it was made', function () {
    $this->travelTo(Carbon::parse('2026-12-18 09:00:00'));
    $program = Program::factory()->create();
    $token = app(CreateProgramToken::class)->handle($program, 'Runner');
    $updatedAt = storedToken($program, 'Runner')->updated_at;

    expect(storedToken($program, 'Runner')->getAttribute('last_used_at'))->toBeNull();

    $this->travelTo(Carbon::parse('2026-12-18 10:00:00'));
    apiCall($token)->assertOk();

    expect(Carbon::parse(storedToken($program, 'Runner')->getAttribute('last_used_at'))->toDateTimeString())->toBe('2026-12-18 10:00:00');

    $this->travelTo(Carbon::parse('2026-12-19 08:30:00'));
    mcpCall($token)->assertOk();

    $stored = storedToken($program, 'Runner');
    expect(Carbon::parse($stored->getAttribute('last_used_at'))->toDateTimeString())->toBe('2026-12-19 08:30:00')
        ->and($stored->updated_at?->toDateTimeString())->toBe($updatedAt?->toDateTimeString());
});

test("a person's token authenticates as the person through the same group, and its use is recorded", function () {
    $this->travelTo(Carbon::parse('2026-12-18 09:00:00'));
    app(ClientRepository::class)->createPersonalAccessGrantClient('Hub people', 'users');
    $person = User::factory()->create(['name' => 'Test User', 'email' => 'test@example.com']);
    $token = $person->createToken('Laptop')->accessToken;

    apiCall($token)->assertOk()->assertExactJson(['type' => 'user', 'id' => $person->id, 'name' => 'Test User']);
    mcpCall($token)->assertOk()->assertJsonPath('result.structuredContent.type', 'user');

    expect(Carbon::parse(storedToken($person, 'Laptop')->getAttribute('last_used_at'))->toDateTimeString())->toBe('2026-12-18 09:00:00');
});

test('a token from a client with no provider is never taken as a program', function () {
    $program = Program::factory()->create();
    app(ClientRepository::class)->createPersonalAccessGrantClient('No provider', null);

    $token = app(PersonalAccessTokenFactory::class)->make($program->id, 'Orphan', ['*'], 'users')->accessToken;

    expect(User::find($program->id))->toBeNull()
        ->and(Token::query()->where('name', 'Orphan')->sole()->client->provider)->toBeNull();

    apiCall($token)->assertUnauthorized();
    mcpCall($token)->assertUnauthorized();
});

test('the token is shown once: Hub keeps only its id', function () {
    $program = Program::factory()->create(['name' => 'Factory']);

    expect(Artisan::call('program:token', ['program' => 'Factory', 'name' => 'Mac mini runner']))->toBe(0);
    $output = Artisan::output();
    preg_match_all('/eyJ[\w-]+\.[\w-]+\.[\w-]+/', $output, $printed);

    expect($output)->toContain("It won't be shown again")
        ->and($printed[0])->toHaveCount(1);

    $token = $printed[0][0];
    apiCall($token)->assertOk()->assertJsonPath('id', $program->id);

    $row = collect((array) DB::table('oauth_access_tokens')->sole());

    expect($row->filter(fn (mixed $value) => is_string($value) && str_contains($value, $token)))->toBeEmpty()
        ->and($row->get('id'))->toBe(storedToken($program, 'Mac mini runner')->id)
        ->and(strlen($token))->toBeGreaterThan(strlen((string) $row->get('id')));
});

/**
 * The OAuth server dates and checks tokens by the real clock, not the test's, so the year is checked against the real
 * time, and in the token's own `exp` claim, which is what refuses it once the year is up.
 */
test('a token lasts a year', function () {
    $program = Program::factory()->create();
    $before = CarbonImmutable::now()->addYear()->subSeconds(5);
    $token = app(CreateProgramToken::class)->handle($program, 'Runner');
    $after = CarbonImmutable::now()->addYear()->addSeconds(5);

    $expiresAt = storedToken($program, 'Runner')->expires_at;
    $claims = json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);

    expect($expiresAt?->between($before, $after))->toBeTrue()
        ->and((int) $claims['exp'])->toBe($expiresAt?->getTimestamp());

    apiCall($token)->assertOk();
});

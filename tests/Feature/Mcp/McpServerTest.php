<?php

use App\Actions\Programs\CreateProgramToken;
use App\Actions\Programs\RevokeProgramToken;
use App\Models\Program;
use App\Models\User;
use Carbon\CarbonInterval;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;

/**
 * Ask for the names of the tools listed.
 *
 * @return list<string>
 */
function toolsListed(string $token): array
{
    return array_column(askHub($token, 'tools/list')->assertOk()->json('result.tools'), 'name');
}

test("a program's own token acts as the program, also when a person has the same id", function () {
    $this->travelTo('2026-12-30 09:00:00');
    $program = Program::factory()->create(['name' => 'Factory']);
    User::factory()->create(['id' => $program->id]);
    $token = app(CreateProgramToken::class)->handle($program, 'Runner');

    askHubWhoIAm($token)->assertOk()
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.content.0.text', 'You act as Factory, a program.')
        ->assertJsonPath('result.structuredContent', ['type' => 'program', 'name' => 'Factory']);

    expect(Token::query()->sole()->getAttribute('last_used_at'))->toBe('2026-12-30 09:00:00');
});

test("a person's own token acts as the person", function () {
    app(ClientRepository::class)->createPersonalAccessGrantClient('Hub people', 'users');
    $token = User::factory()->create(['name' => 'Ada Member', 'email' => 'ada@example.com'])->createToken('Laptop', ['mcp:use'])->accessToken;

    askHubWhoIAm($token)->assertOk()
        ->assertJsonPath('result.content.0.text', 'You act as Ada Member (ada@example.com), a person.')
        ->assertJsonPath('result.structuredContent', ['type' => 'person', 'name' => 'Ada Member', 'email' => 'ada@example.com']);
});

test('a token that is missing, made up, revoked or out of date gets a 401 that leads to signing in', function (Closure $token, array $headers) {
    $logged = [];
    Event::listen(function (MessageLogged $message) use (&$logged): void {
        $logged[] = $message->message;
    });

    askHub($token->call($this), 'initialize', headers: $headers)
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/json')
        ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"');

    // Passport reports each one, but it's not an error of Hub's.
    expect($logged)->toBe([]);
})->with([
    'none' => [fn (): ?string => null],
    'made up' => [fn (): string => 'not-a-real-token'],
    'revoked' => [function (): string {
        $program = Program::factory()->create();
        $token = app(CreateProgramToken::class)->handle($program, 'Runner');
        app(RevokeProgramToken::class)->handle($program, 'Runner');

        return $token;
    }],
    'out of date' => [function (): string {
        Passport::personalAccessTokensExpireIn(CarbonInterval::minutes(-1));

        return app(CreateProgramToken::class)->handle(Program::factory()->create(), 'Runner');
    }],
])->with([
    'asking for JSON' => [[]],
    'asking for anything' => [['Accept' => '*/*']],
    'asking for a page' => [['Accept' => 'text/html']],
]);

test('a token without the scope is refused', function () {
    Passport::actingAs(User::factory()->create());

    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertForbidden();
});

test('another website is refused, and nothing but a POST works', function () {
    $token = app(CreateProgramToken::class)->handle(Program::factory()->create(), 'Runner');

    askHub($token, 'tools/list', headers: ['Origin' => 'https://example.com'])->assertForbidden();
    askHub($token, 'tools/list', headers: ['Origin' => config('app.url')])->assertOk();

    $this->get('/mcp')->assertMethodNotAllowed();
    $this->delete('/mcp')->assertMethodNotAllowed();
});

test('being signed in to the website is not enough', function () {
    asANewRequest();

    $this->actingAs(User::factory()->create())->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertUnauthorized();
});

test('each person and program has 300 calls a minute of their own', function () {
    $program = Program::factory()->create();
    $token = app(CreateProgramToken::class)->handle($program, 'Runner');
    app(ClientRepository::class)->createPersonalAccessGrantClient('Hub people', 'users');
    $sameId = User::factory()->create(['id' => $program->id])->createToken('Laptop', ['mcp:use'])->accessToken;

    foreach (range(1, 300) as $call) {
        askHub($token, 'ping')->assertOk();
    }

    askHub($token, 'ping')->assertTooManyRequests()->assertHeader('Content-Type', 'application/json');
    askHub($sameId, 'ping')->assertOk();

    $this->travel(61)->seconds();
    askHub($token, 'ping')->assertOk();
});

test("the instructions explain Hub's words, and name no tool that isn't listed", function () {
    $token = app(CreateProgramToken::class)->handle(Program::factory()->create(), 'Runner');

    $answer = askHub($token, 'initialize', [
        'protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1'],
    ])->assertOk()->assertJsonPath('result.serverInfo.name', 'Hub');
    $instructions = $answer->json('result.instructions');

    expect($instructions)->toContain('**Project:**', '**Issue:**', '**Initiative:**', '**Reporter:**', '**Program:**');

    preg_match_all('/`([a-z][a-z_-]*)`/', $instructions, $named);
    // A reply's field and an argument, not tools.
    $tools = array_values(array_diff($named[1], ['next_cursor', 'cursor']));

    expect($tools)->toEqualCanonicalizing(toolsListed($token))
        // Claude Code cuts them there.
        ->and(mb_strlen($instructions))->toBeLessThan(4096);
});

test('whoami is listed as changing nothing', function () {
    $token = app(CreateProgramToken::class)->handle(Program::factory()->create(), 'Runner');

    askHub($token, 'tools/list')->assertOk()
        ->assertJsonPath('result.tools.0.name', 'whoami')
        ->assertJsonPath('result.tools.0.annotations.readOnlyHint', true);
});

test('every reading tool is listed as changing nothing, and three may give a long result', function () {
    $token = app(CreateProgramToken::class)->handle(Program::factory()->create(), 'Runner');

    $tools = collect(askHub($token, 'tools/list')->assertOk()->json('result.tools'))->keyBy('name');

    expect($tools->keys()->all())->toBe([
        'whoami', 'list_projects', 'list_labels', 'get_issue', 'list_comments', 'list_initiatives', 'get_initiative', 'search_issues', 'list_issues', 'get_file',
        'create_issue', 'update_issue', 'edit_description', 'add_comment', 'create_initiative', 'update_initiative',
        'start_upload', 'finish_upload', 'upload_file',
    ])
        ->and($tools->reject(fn (array $tool): bool => $tool['annotations']['readOnlyHint'] === true)->keys()->all())
        ->toBe(['create_issue', 'update_issue', 'edit_description', 'add_comment', 'create_initiative', 'update_initiative', 'start_upload', 'finish_upload', 'upload_file'])
        ->and($tools->map(fn (array $tool): ?int => $tool['_meta']['anthropic/maxResultSizeChars'] ?? null)->filter()->all())
        ->toBe(['get_issue' => 200000, 'list_comments' => 200000, 'get_initiative' => 200000])
        ->and($tools['search_issues']['inputSchema']['properties']['statuses']['items']['enum'])->toContain('In Progress')
        ->and($tools['list_initiatives']['inputSchema']['properties']['statuses']['items']['enum'])->toContain('Planned')
        ->and($tools['list_issues']['inputSchema']['properties']['statuses']['items']['enum'])->toContain('In Progress')
        ->and($tools['list_issues']['inputSchema']['properties']['status_types']['items']['enum'])->toContain('started')
        ->and($tools['list_issues']['inputSchema']['properties']['sort']['enum'])->toBe(['oldest', 'newest', 'priority']);
});

test('the tools that change things say what they may do, and what their arguments take', function () {
    $tools = collect(askHub(mcpToken(), 'tools/list')->assertOk()->json('result.tools'))->keyBy('name');
    $hints = fn (string $tool): array => array_diff_key($tools[$tool]['annotations'], ['title' => true]);
    $adds = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false];

    expect($hints('update_issue'))->toBe([...$adds, 'destructiveHint' => true])
        ->and($hints('edit_description'))->toBe([...$adds, 'destructiveHint' => true])
        ->and($hints('add_comment'))->toBe($adds)
        ->and($hints('create_issue'))->toBe($adds)
        ->and($hints('create_initiative'))->toBe($adds)
        ->and($hints('update_initiative'))->toBe([...$adds, 'destructiveHint' => true])
        ->and($tools['create_initiative']['inputSchema']['required'])->toBe(['project', 'name'])
        ->and($tools['create_initiative']['inputSchema']['properties']['status']['enum'])->toContain('Planned')
        ->and($tools['update_initiative']['inputSchema']['required'])->toBe(['id'])
        ->and($tools['edit_description']['inputSchema']['required'])->toBe(['action', 'text'])
        ->and($hints('start_upload'))->toBe($adds)
        ->and($hints('finish_upload'))->toBe([...$adds, 'idempotentHint' => true])
        ->and($hints('upload_file'))->toBe([...$adds, 'idempotentHint' => true])
        ->and($tools['start_upload']['inputSchema']['required'])->toBe(['name', 'size', 'sha256'])
        ->and($tools['finish_upload']['inputSchema']['required'])->toBe(['id'])
        ->and($tools['upload_file']['inputSchema']['required'])->toBe(['name', 'content']);

    $create = $tools['create_issue']['inputSchema'];
    expect($create['required'])->toBe(['project', 'title'])
        ->and($create['properties']['status']['enum'])->toBe(['Triage', 'Backlog', 'Todo', 'In Progress', 'In Review', 'Done', 'Canceled'])
        ->and(array_keys($create['properties']['links']['properties']))->toBe(['blocks', 'blocked_by', 'related']);

    $update = $tools['update_issue']['inputSchema'];
    expect($update['required'])->toBe(['id'])
        ->and($update['properties']['priority']['enum'])->toBe(['None', 'Urgent', 'High', 'Medium', 'Low', 'No priority'])
        ->and(array_keys($update['properties']['add_links']['properties']))->toBe(['blocks', 'blocked_by', 'related'])
        ->and($update['properties']['add_links']['additionalProperties'])->toBeFalse()
        ->and($update['properties']['comment']['description'])->toContain('within 10 minutes')
        ->and($tools['edit_description']['inputSchema']['properties']['action']['enum'])
        ->toBe(['append', 'insert_before', 'insert_after', 'replace_text', 'replace_all']);
});

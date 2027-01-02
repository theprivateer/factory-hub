<?php

use App\Actions\Linear\LinearApi;
use App\Actions\Linear\LinearReadFailed;
use App\Models\Issue;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/** What Linear or a person wrote, which no failure may repeat. */
const LINEAR_PRIVATE_TEXT = 'Zanzibar';

beforeEach(function () {
    $this->travelTo('2026-01-15 10:00:00');
    Sleep::fake();
});

/**
 * Why something couldn't be read, after checking that it tells nothing it shouldn't, in a trace with its arguments too.
 */
function linearFailure(Closure $attempt): string
{
    $ignoresArguments = ini_set('zend.exception_ignore_args', '0');
    $length = ini_set('zend.exception_string_param_max_len', '1000');

    try {
        $attempt();
    } catch (LinearReadFailed $failure) {
        // As far as the test's call into the app: below that are the test's own arguments.
        [$above, $below] = explode(basename(__FILE__).'(', (string) $failure, 2);
        $shown = $above.Str::before($below, "\n");

        expect($failure->getPrevious())->toBeNull()
            ->and($shown)->toContain('LinearApi->')
            ->and($shown)->not->toContain(LINEAR_TEST_KEY)
            ->and($shown)->not->toContain(LINEAR_PRIVATE_TEXT);

        return $failure->getMessage();
    } finally {
        ini_set('zend.exception_ignore_args', (string) $ignoresArguments);
        ini_set('zend.exception_string_param_max_len', (string) $length);
    }

    throw new RuntimeException('It should have failed.');
}

/**
 * Have Linear answer everything with this.
 */
function linearAnswers(Closure $answer): void
{
    fakeLinear([], [], fn (string $list, int $page, Request $request) => $answer($request));
}

/**
 * A page of teams with these changes to it, by path.
 *
 * @param  array<string, mixed>  $changes
 */
function teamsPage(array $changes): Closure
{
    $answer = ['data' => ['teams' => [
        'nodes' => [linearTeam('GRDN', LINEAR_PRIVATE_TEXT)],
        'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
    ]]];

    foreach ($changes as $path => $value) {
        data_set($answer, $path, $value);
    }

    return fn () => Http::response($answer);
}

test('it asks for every page with the key as it is, and keeps a repeated id once', function () {
    $garden = linearTeam('GRDN', 'Garden');
    $shed = linearTeam('SHED', 'Shed');
    $pond = linearTeam('POND', 'Pond');
    fakeLinear([$garden, $shed, $shed, $pond, $garden]);

    expect(app(LinearApi::class)->teams())->toBe([$garden, $shed, $pond]);

    $requests = Http::recorded()->map(fn (array $pair): Request => $pair[0])->values();
    expect($requests->map(fn (Request $request): array => $request['variables'])->all())->toBe([
        ['first' => 250, 'after' => null],
        ['first' => 250, 'after' => 'cursor-2'],
        ['first' => 250, 'after' => 'cursor-4'],
    ]);

    foreach ($requests as $request) {
        expect($request->method().' '.$request->url())->toBe('POST https://api.linear.app/graphql')
            ->and($request->header('Authorization'))->toBe([LINEAR_TEST_KEY])
            ->and($request->header('User-Agent'))->toBe(['Hub']);
    }
});

test('it reads labels with everything Hub needs of them, and does not ask for archived ones', function () {
    $labels = [
        linearGroup('Kind', ['groupType' => 'multiSelect', 'description' => 'What it is.']),
        linearLabel('Leak', ['retiredBy' => ['id' => 'person-1']], 'GRDN', 'group-Kind'),
        linearLabel('ready', ['createdAt' => '2026-01-01T00:00:00Z', 'description' => '']),
    ];
    fakeLinear([], $labels);

    expect(app(LinearApi::class)->labels())->toBe($labels);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request['query'], 'includeArchived'));
});

test('a workspace with no labels is not a failure', function () {
    fakeLinear([linearTeam('GRDN', 'Garden')]);

    expect(app(LinearApi::class)->labels())->toBe([]);
});

test('a key that is missing or cannot be sent is refused without asking', function (?string $key, string $reason) {
    fakeLinear([linearTeam('GRDN', 'Garden')]);
    config(['services.linear.api_key' => $key]);

    expect(linearFailure(fn () => app(LinearApi::class)->ensureKey()))->toBe($reason)
        ->and(linearFailure(fn () => app(LinearApi::class)->teams()))->toBe($reason);
    Http::assertNothingSent();
})->with([
    'none' => [null, 'Set LINEAR_API_KEY first (docs/linear-import.md).'],
    'empty' => ['', 'Set LINEAR_API_KEY first (docs/linear-import.md).'],
    'two lines' => [LINEAR_TEST_KEY."\nX-Other: 1", "LINEAR_API_KEY has a space or another character that a key can't have."],
    'a newline at the end' => [LINEAR_TEST_KEY."\n", "LINEAR_API_KEY has a space or another character that a key can't have."],
    'not ASCII' => [LINEAR_TEST_KEY.'é', "LINEAR_API_KEY has a space or another character that a key can't have."],
]);

test('an answer that is not the whole of what was asked for is a failure, tried once', function (Closure $answer, string $reason) {
    linearAnswers($answer);

    expect(linearFailure(fn () => app(LinearApi::class)->teams()))->toBe($reason);
    Http::assertSentCount(1);
})->with([
    'a 401' => [fn () => Http::response(LINEAR_PRIVATE_TEXT, 401), 'Linear refused Hub (401). Check LINEAR_API_KEY.'],
    'a 403 with a code' => [fn () => Http::response(['errors' => [['message' => LINEAR_PRIVATE_TEXT, 'extensions' => ['code' => 'FORBIDDEN']]]], 403), 'Linear refused Hub (403, FORBIDDEN). Check LINEAR_API_KEY.'],
    'a 400 with a code' => [fn () => Http::response(['errors' => [['message' => LINEAR_PRIVATE_TEXT, 'extensions' => ['code' => 'INVALID_INPUT']]]], 400), "Linear didn't give what Hub asked for (400, INVALID_INPUT). Check LINEAR_API_KEY. If it's right, Hub may need a change."],
    'errors beside whole data' => [fn () => teamsPage(['errors' => [['message' => LINEAR_PRIVATE_TEXT]]])(), "Linear didn't give what Hub asked for (200). Check LINEAR_API_KEY. If it's right, Hub may need a change."],
    'errors in another form' => [fn () => teamsPage(['errors' => ['message' => LINEAR_PRIVATE_TEXT]])(), "Linear didn't give what Hub asked for (200). Check LINEAR_API_KEY. If it's right, Hub may need a change."],
    'a code that is not safe to show' => [fn () => Http::response(['errors' => [['extensions' => ['code' => LINEAR_PRIVATE_TEXT]]]]), "Linear didn't give what Hub asked for (200). Check LINEAR_API_KEY. If it's right, Hub may need a change."],
    'a 204' => [fn () => Http::response('', 204), "Linear didn't give what Hub asked for (204). Check LINEAR_API_KEY. If it's right, Hub may need a change."],
    'a limit with a time' => [fn () => Http::response(LINEAR_PRIVATE_TEXT, 429, ['Retry-After' => '90']), "Linear's limit is reached (429). Try again after 2026-01-15 10:01:30 UTC."],
    'a limit without one' => [fn () => Http::response(LINEAR_PRIVATE_TEXT, 429), "Linear's limit is reached (429). Try again after 2026-01-15 10:01:00 UTC."],
    'a limit by its code' => [fn () => Http::response(['errors' => [['message' => LINEAR_PRIVATE_TEXT, 'extensions' => ['code' => 'RATELIMITED']]]], 400), "Linear's limit is reached (400). Try again after 2026-01-15 10:01:00 UTC."],
    'a limit by its code in a 5xx' => [fn () => Http::response(['errors' => [['extensions' => ['code' => 'RATELIMITED']]]], 503), "Linear's limit is reached (503). Try again after 2026-01-15 10:01:00 UTC."],
    'a redirect' => [fn () => Http::response('', 302, ['Location' => 'https://example.com/'.LINEAR_PRIVATE_TEXT]), "Linear sent Hub to another address that it won't follow (302)."],
    'not JSON' => [fn () => Http::response('<p>'.LINEAR_PRIVATE_TEXT), "Linear's answer couldn't be read: it isn't a JSON object."],
    'a list' => [fn () => Http::response([]), "Linear's answer couldn't be read: it isn't a JSON object."],
]);

test('teams in another form are a failure, never no teams', function (array $changes, string $fields) {
    linearAnswers(teamsPage($changes));

    expect(linearFailure(fn () => app(LinearApi::class)->teams()))
        ->toBe("Linear's answer isn't in the form Hub expects. In teams, look at: {$fields}.");
})->with([
    'no data' => [['data' => null], 'nodes or pageInfo'],
    'no list' => [['data.teams' => null], 'nodes or pageInfo'],
    'no nodes' => [['data.teams.nodes' => null], 'nodes or pageInfo'],
    'nodes as an object' => [['data.teams.nodes' => (object) []], 'nodes or pageInfo'],
    'no page info' => [['data.teams.pageInfo' => null], 'nodes or pageInfo'],
    'a null team' => [['data.teams.nodes' => [null]], 'nodes'],
    'a list for a team' => [['data.teams.nodes' => [[]]], 'nodes'],
    'an empty team' => [['data.teams.nodes' => [(object) []]], 'id, name, key'],
    'a number for a name' => [['data.teams.nodes.0.name' => 7], 'name'],
    'a null byte' => [['data.teams.nodes.0.name' => LINEAR_PRIVATE_TEXT."\0"], 'name'],
    'another page but no cursor' => [['data.teams.pageInfo.hasNextPage' => true], 'endCursor'],
]);

test('a cursor that comes again is a failure', function () {
    linearAnswers(teamsPage(['data.teams.pageInfo' => ['hasNextPage' => true, 'endCursor' => 'cursor-2']]));

    expect(linearFailure(fn () => app(LinearApi::class)->teams()))
        ->toBe("Linear's answer isn't in the form Hub expects. In teams, look at: endCursor.");
    Http::assertSentCount(2);
});

test('no teams at all is a failure', function () {
    fakeLinear([]);

    expect(linearFailure(fn () => app(LinearApi::class)->teams()))
        ->toBe('Linear gave no teams. Check what the key in LINEAR_API_KEY can see.');
});

test('a label with a field missing is a failure', function (string $field) {
    fakeLinear([], [linearLabel('ready'), Arr::except(linearLabel(LINEAR_PRIVATE_TEXT, ['description' => LINEAR_PRIVATE_TEXT]), $field)]);

    expect(linearFailure(fn () => app(LinearApi::class)->labels()))
        ->toBe("Linear's answer isn't in the form Hub expects. In issueLabels, look at: {$field}.");
})->with(['id', 'name', 'color', 'description', 'isGroup', 'groupType', 'createdAt', 'parent', 'team', 'retiredBy']);

test('a label with a field in another form is a failure', function (string $field, mixed $value, ?string $named = null) {
    fakeLinear([], [linearLabel(LINEAR_PRIVATE_TEXT, [$field => $value])]);

    expect(linearFailure(fn () => app(LinearApi::class)->labels()))
        ->toBe("Linear's answer isn't in the form Hub expects. In issueLabels, look at: ".($named ?? $field).'.');
})->with([
    'an unknown type of group' => ['groupType', LINEAR_PRIVATE_TEXT],
    'an empty type of group' => ['groupType', ''],
    'a number for whether it is a group' => ['isGroup', 1],
    'a list for a description' => ['description', [LINEAR_PRIVATE_TEXT]],
    'a time that is not one' => ['createdAt', 'tomorrow'],
    'a day that is not one' => ['createdAt', '2026-13-45T00:00:00Z'],
    'retired by nobody' => ['retiredBy', ''],
    'retired by something else' => ['retiredBy', false],
    'retired by an empty object' => ['retiredBy', (object) []],
    'a group with no id' => ['parent', ['id' => null], 'parent.id'],
    'a group with an empty id' => ['parent', ['id' => ''], 'parent.id'],
    'a team with no key' => ['team', (object) []],
]);

test('it reads projects with everything Hub needs of them, every page, archived ones too', function () {
    $projects = [
        linearProject('Pond liner', ['description' => 'Stop the leak.', 'content' => "# Plan\n\nDig.", 'trashed' => false], ['GRDN', 'SHED'], 'started'),
        linearProject('New roof', ['content' => '', 'trashed' => true, 'createdAt' => '2025-03-04T05:06:07Z'], status: 'paused'),
        linearProject('Old fence', status: 'canceled'),
    ];
    fakeLinear([], projects: $projects);

    expect(app(LinearApi::class)->projects())->toBe($projects);

    $queries = Http::recorded()->map(fn (array $pair): string => $pair[0]['query'])->values();
    expect($queries)->toHaveCount(2)
        ->and($queries[0])->toContain('projects(first: $first, after: $after, includeArchived: true)')
        ->and($queries[0])->toContain('teams(first: 10)');
});

test('a workspace with no projects is not a failure', function () {
    fakeLinear([linearTeam('GRDN', 'Garden')]);

    expect(app(LinearApi::class)->projects())->toBe([]);
});

test('a project with no teams is not a failure', function () {
    $project = linearProject('Pond liner', teams: []);
    fakeLinear([], projects: [$project]);

    expect(app(LinearApi::class)->projects())->toBe([$project]);
});

test('a project with a field missing is a failure', function (string $field, ?string $named = null) {
    $project = linearProject(LINEAR_PRIVATE_TEXT, ['description' => LINEAR_PRIVATE_TEXT, 'content' => LINEAR_PRIVATE_TEXT]);
    fakeLinear([], projects: [linearProject('Pond liner'), Arr::except($project, $field)]);

    expect(linearFailure(fn () => app(LinearApi::class)->projects()))
        ->toBe("Linear's answer isn't in the form Hub expects. In projects, look at: ".($named ?? $field).'.');
})->with([
    ['id'], ['name'], ['description'], ['content'], ['trashed'], ['createdAt'], ['status'],
    ['teams', 'teams, teams.pageInfo.hasNextPage, teams.nodes'],
]);

test('a project with a field in another form is a failure', function (string $path, mixed $value, ?string $named = null) {
    $project = linearProject(LINEAR_PRIVATE_TEXT, ['description' => LINEAR_PRIVATE_TEXT, 'content' => LINEAR_PRIVATE_TEXT]);
    data_set($project, $path, $value);
    fakeLinear([], projects: [$project]);

    expect(linearFailure(fn () => app(LinearApi::class)->projects()))
        ->toBe("Linear's answer isn't in the form Hub expects. In projects, look at: ".($named ?? $path).'.');
})->with([
    'a null summary' => ['description', null],
    'a summary with a null byte' => ['description', LINEAR_PRIVATE_TEXT."\0"],
    'a list for a description' => ['content', [LINEAR_PRIVATE_TEXT]],
    'a description with a null byte' => ['content', LINEAR_PRIVATE_TEXT."\0"],
    'a number for whether it is in the trash' => ['trashed', 1],
    'empty text for whether it is in the trash' => ['trashed', ''],
    'a time that is not one' => ['createdAt', 'tomorrow'],
    'an unknown type of status' => ['status.type', LINEAR_PRIVATE_TEXT],
    'an empty type of status' => ['status.type', ''],
    'no type of status' => ['status.type', null],
    'a status with no type' => ['status', ['name' => LINEAR_PRIVATE_TEXT], 'status'],
    'no list of teams' => ['teams.nodes', null],
    'empty text for the list of teams' => ['teams.nodes', ''],
    'an empty object for the list of teams' => ['teams.nodes', (object) []],
    'teams as an object' => ['teams.nodes', ['first' => ['id' => 'team-GRDN', 'key' => 'GRDN']]],
    'a null team' => ['teams.nodes.0', null, 'teams.nodes.0, teams.nodes.0.id, teams.nodes.0.key'],
    'a team with no id' => ['teams.nodes.0', ['key' => 'GRDN'], 'teams.nodes.0.id'],
    'a team with no key' => ['teams.nodes.0', ['id' => 'team-GRDN'], 'teams.nodes.0.key'],
    'more teams than were asked for' => ['teams.pageInfo.hasNextPage', true],
    'not saying whether there are more teams' => ['teams.pageInfo', [], 'teams.pageInfo, teams.pageInfo.hasNextPage'],
    'a null for whether there are more teams' => ['teams.pageInfo.hasNextPage', null],
    'text for whether there are more teams' => ['teams.pageInfo.hasNextPage', 'false'],
]);

test('it reads issues with everything Hub needs of them, every page, archived ones too, 50 at a time', function () {
    $issues = [
        linearIssue('GRDN-1', [
            'priority' => 4, 'startedAt' => '2025-03-05T00:00:00.000Z', 'completedAt' => '2025-03-06T00:00:00Z', 'trashed' => false, 'project' => ['id' => 'project-Pond liner'],
        ], 'Done', ['label-Leak', 'label-Drip'], array_map(fn (string $type): array => linearRelation('GRDN-1', $type, 'SHED-2'), ['blocks', 'duplicate', 'related', 'similar']), 'SHED-2'),
        linearIssue('SHED-2', ['description' => null, 'trashed' => true, 'previousIdentifiers' => ['GRDN-2', 'not one', '']]),
        linearIssue('GRDN-3', ['description' => '', 'number' => Issue::NUMBER_MAX]),
    ];
    fakeLinear([linearTeam('GRDN', 'Garden')], issues: [[...$issues[0], 'number' => 1.0, 'priority' => 4.0], $issues[1], $issues[2]]);

    expect(app(LinearApi::class)->issues())->toBe($issues);

    $requests = Http::recorded()->map(fn (array $pair): Request => $pair[0])->values();
    expect($requests->map(fn (Request $request): array => $request['variables'])->all())->toBe([['first' => 50, 'after' => null], ['first' => 50, 'after' => 'cursor-2']])
        ->and($requests[0]['query'])->toContain('issues(first: $first, after: $after, includeArchived: true)')
        ->and($requests[0]['query'])->toContain('relations(first: 50)');
});

test('a whole number that Linear writes with a fraction of nothing is read as one', function () {
    $issue = json_encode(linearIssue('GRDN-1'));
    linearAnswers(fn () => Http::response('{"data": {"issues": {"nodes": ['.str_replace(['"number":1,', '"priority":0,'], ['"number":1.0,', '"priority":0.0,'], $issue).'], "pageInfo": {"hasNextPage": false, "endCursor": null}}}}'));

    expect(app(LinearApi::class)->issues())->toBe([linearIssue('GRDN-1')]);
});

test('a workspace with no issues is not a failure', function () {
    fakeLinear([linearTeam('GRDN', 'Garden')]);

    expect(app(LinearApi::class)->issues())->toBe([]);
});

test('an issue with a field missing is a failure', function (string $field, ?string $named = null) {
    $issue = linearIssue('GRDN-1', ['title' => LINEAR_PRIVATE_TEXT, 'description' => LINEAR_PRIVATE_TEXT]);
    fakeLinear([], issues: [linearIssue('GRDN-2'), Arr::except($issue, $field)]);

    expect(linearFailure(fn () => app(LinearApi::class)->issues()))
        ->toBe("Linear's answer isn't in the form Hub expects. In issues, look at: ".($named ?? $field).'.');
})->with([
    ['id'], ['number'], ['title'], ['description'], ['priority'], ['createdAt'], ['updatedAt'], ['startedAt'], ['completedAt'],
    ['trashed'], ['labelIds'], ['previousIdentifiers'], ['state'], ['team'], ['project'], ['parent'],
    ['relations', 'relations, relations.pageInfo.hasNextPage, relations.nodes'],
]);

test('an issue with a field in another form is a failure', function (string $path, mixed $value, ?string $named = null) {
    $issue = linearIssue('GRDN-1', ['title' => LINEAR_PRIVATE_TEXT, 'description' => LINEAR_PRIVATE_TEXT], relations: [linearRelation('GRDN-1', 'blocks', 'GRDN-2')]);
    data_set($issue, $path, $value);
    fakeLinear([], issues: [$issue]);

    expect(linearFailure(fn () => app(LinearApi::class)->issues()))
        ->toBe("Linear's answer isn't in the form Hub expects. In issues, look at: ".($named ?? $path).'.');
})->with([
    'no number' => ['number', 0],
    'part of a number' => ['number', 1.5],
    'a number as text' => ['number', '1'],
    'a number that is too big' => ['number', 2_147_483_648],
    'a priority that is not one' => ['priority', 5],
    'part of a priority' => ['priority', 0.5],
    'a title with a null byte' => ['title', LINEAR_PRIVATE_TEXT."\0"],
    'a list for a description' => ['description', [LINEAR_PRIVATE_TEXT]],
    'a description with a null byte' => ['description', LINEAR_PRIVATE_TEXT."\0"],
    'no time it was updated' => ['updatedAt', null],
    'a time that is not one' => ['createdAt', 'tomorrow'],
    'a start that is not a time' => ['startedAt', 'tomorrow'],
    'an empty start' => ['startedAt', ''],
    'an empty end' => ['completedAt', ''],
    'a number for whether it is in the trash' => ['trashed', 1],
    'empty text for whether it is in the trash' => ['trashed', ''],
    'text for the labels' => ['labelIds', LINEAR_PRIVATE_TEXT],
    'an empty object for the labels' => ['labelIds', (object) []],
    'a null label' => ['labelIds', [null], 'labelIds.0'],
    'no list of old identifiers' => ['previousIdentifiers', null],
    'text for the old identifiers' => ['previousIdentifiers', LINEAR_PRIVATE_TEXT],
    'an empty object for the old identifiers' => ['previousIdentifiers', (object) []],
    'a null old identifier' => ['previousIdentifiers', ['GRDN-5', null], 'previousIdentifiers.1'],
    'a number for an old identifier' => ['previousIdentifiers', [5], 'previousIdentifiers.0'],
    'an unknown type of status' => ['state.type', LINEAR_PRIVATE_TEXT],
    'a status with no name' => ['state.name', ''],
    'a status with no type' => ['state', ['name' => LINEAR_PRIVATE_TEXT], 'state'],
    'a team with no id' => ['team', ['key' => 'GRDN'], 'team'],
    'a team with an empty key' => ['team.key', ''],
    'empty text for the project' => ['project', ''],
    'a project with no id' => ['project', ['id' => null], 'project.id'],
    'empty text for the parent' => ['parent', ''],
    'a parent with no id' => ['parent', (object) []],
    'no list of links' => ['relations.nodes', null],
    'an empty object for the list of links' => ['relations.nodes', (object) []],
    'an unknown type of link' => ['relations.nodes.0.type', LINEAR_PRIVATE_TEXT],
    'a link with no id' => ['relations.nodes.0.id', null],
    'a link to nothing' => ['relations.nodes.0.relatedIssue', null],
    'a link to something with no id' => ['relations.nodes.0.relatedIssue.id', ''],
    'more links than were asked for' => ['relations.pageInfo.hasNextPage', true],
]);

test('it tries three times when Linear is down, a second apart', function (Closure $answer, string $reason) {
    linearAnswers($answer);

    expect(linearFailure(fn () => app(LinearApi::class)->teams()))->toBe($reason);
    Http::assertSentCount(3);
    Sleep::assertSequence([Sleep::for(1)->second(), Sleep::for(1)->second()]);
})->with([
    'a 5xx' => [fn () => Http::response(LINEAR_PRIVATE_TEXT, 503), 'Linear is having trouble (503).'],
    'no connection' => [fn (Request $request) => Http::failedConnection(LINEAR_PRIVATE_TEXT)($request), "Linear couldn't be reached."],
]);

test('it carries on when a later try works', function () {
    $tries = 0;
    fakeLinear([linearTeam('GRDN', 'Garden')], [], function () use (&$tries) {
        return ++$tries === 1 ? Http::response('', 502) : null;
    });

    expect(app(LinearApi::class)->teams())->toHaveCount(1);
    Http::assertSentCount(2);
});

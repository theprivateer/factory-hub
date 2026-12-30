<?php

use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Comment;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\Label;
use App\Models\LabelGroup;
use App\Models\Project;
use Illuminate\Support\Arr;

beforeEach(function () {
    $this->travelTo('2026-12-20 12:00:00');
    $this->project = Project::factory()->create(['key' => 'HUB']);
    $this->token = mcpToken();
    $this->make = fn (array $attributes = []): Issue => Issue::factory()->inProject($this->project)->create($attributes);
});

/**
 * @param  array<string, mixed>  $arguments
 * @return list<string>
 */
function listedIds(string $token, array $arguments = []): array
{
    return array_column(toolData($token, 'list_issues', $arguments)['issues'], 'id');
}

/**
 * Every page of a list, from a cursor if one is given.
 *
 * @param  array<string, mixed>  $arguments
 * @return list<string>
 */
function everyPage(string $token, array $arguments, ?string $cursor = null): array
{
    $ids = [];

    do {
        $page = toolData($token, 'list_issues', [...$arguments, ...($cursor === null ? [] : ['cursor' => $cursor])]);
        $ids = [...$ids, ...array_column($page['issues'], 'id')];
        $cursor = $page['next_cursor'];
    } while ($cursor !== null);

    return $ids;
}

test('the ready issues that are not blocked, to do or in the backlog, come oldest first', function () {
    $ready = Label::factory()->create(['name' => 'agent-ready']);
    $blocked = Label::factory()->create(['name' => 'agent-run-blocked']);
    $shed = Project::factory()->create(['key' => 'SHED']);

    // Each status ready and ready but blocked, in two projects, with each one made older than the one before it.
    $minutes = 0;

    foreach ([$this->project, $shed] as $project) {
        foreach (IssueStatus::cases() as $status) {
            foreach ([[$ready], [$ready, $blocked], []] as $labels) {
                $issue = Issue::factory()->inProject($project)->withStatus($status)->create([
                    'title' => "{$status->label()} job",
                    'created_at' => now()->subMinutes(++$minutes),
                ]);
                $issue->labels()->attach(array_column($labels, 'id'));
            }
        }
    }

    $wanted = ['project' => 'HUB', 'labels' => ['agent-ready'], 'without_labels' => ['agent-run-blocked']];
    $byStatus = askHubTool($this->token, 'list_issues', [...$wanted, 'statuses' => ['Backlog', 'Todo'], 'sort' => 'oldest'])->json('result');

    expect($byStatus['content'][0]['text'])->toBe('2 issues, oldest first.')
        ->and($byStatus['structuredContent'])->toBe([
            'total' => 2,
            'issues' => [
                [
                    'id' => 'HUB-7', 'title' => 'Todo job', 'status' => 'Todo', 'status_type' => 'unstarted', 'url' => url('/issues/HUB-7'),
                    'priority' => 'No priority', 'labels' => [['name' => 'agent-ready', 'group' => null]], 'created_at' => '2026-12-20T11:53:00Z',
                ],
                [
                    'id' => 'HUB-4', 'title' => 'Backlog job', 'status' => 'Backlog', 'status_type' => 'backlog', 'url' => url('/issues/HUB-4'),
                    'priority' => 'No priority', 'labels' => [['name' => 'agent-ready', 'group' => null]], 'created_at' => '2026-12-20T11:56:00Z',
                ],
            ],
            'missing_ids' => [],
            'next_cursor' => null,
        ])
        ->and(toolData($this->token, 'list_issues', [...$wanted, 'status_types' => ['backlog', 'unstarted']]))
        ->toBe($byStatus['structuredContent']);
});

test('labels must all be there, and none of the ones without', function () {
    $red = Label::factory()->inGroup(LabelGroup::factory()->create(['name' => 'Colour']))->create(['name' => 'Red']);
    $big = Label::factory()->create(['name' => 'Big']);
    $old = Label::factory()->retired()->create(['name' => 'Old']);

    foreach ([[$red], [$red, $big], [$big], [$old], []] as $labels) {
        ($this->make)()->labels()->attach(array_column($labels, 'id'));
    }

    expect(listedIds($this->token, ['labels' => ['Red', 'Big']]))->toBe(['HUB-2'])
        ->and(listedIds($this->token, ['labels' => [' red ', 'RED']]))->toBe(['HUB-1', 'HUB-2'])
        ->and(listedIds($this->token, ['labels' => ['Old']]))->toBe(['HUB-4'])
        ->and(listedIds($this->token, ['without_labels' => ['Red', 'Big']]))->toBe(['HUB-4', 'HUB-5'])
        ->and(toolData($this->token, 'list_issues', ['labels' => ['Red', 'Big']])['issues'][0]['labels'])
        ->toBe([['name' => 'Big', 'group' => null], ['name' => 'Red', 'group' => 'Colour']])
        // As many names as each list takes.
        ->and(listedIds($this->token, ['labels' => array_fill(0, 50, 'Red')]))->toBe(['HUB-1', 'HUB-2'])
        ->and(listedIds($this->token, ['without_labels' => array_fill(0, 50, 'Red')]))->toBe(['HUB-3', 'HUB-4', 'HUB-5']);
});

test('a project gives its own issues only', function () {
    ($this->make)();
    Issue::factory()->inProject(Project::factory()->create(['key' => 'SHED']))->create();

    expect(listedIds($this->token, ['project' => 'shed']))->toBe(['SHED-1'])
        ->and(listedIds($this->token, ['project' => 'HUB']))->toBe(['HUB-1']);
});

test('statuses and status types match either, and finished issues are included without them', function () {
    foreach (IssueStatus::cases() as $status) {
        Issue::factory()->inProject($this->project)->withStatus($status)->create();
    }

    expect(listedIds($this->token, ['status_types' => ['started']]))->toBe(['HUB-4', 'HUB-5'])
        ->and(listedIds($this->token, ['status_types' => ['started'], 'statuses' => ['Todo']]))->toBe(['HUB-3', 'HUB-4', 'HUB-5'])
        ->and(listedIds($this->token))->toHaveCount(8);
});

test('a parent gives its direct sub-issues, and an initiative its issues', function () {
    $initiative = Initiative::factory()->inProject($this->project)->create();
    $parent = ($this->make)();
    $child = ($this->make)(['parent_id' => $parent->id]);
    ($this->make)(['parent_id' => $child->id]);
    ($this->make)(['initiative_id' => $initiative->id]);
    ($this->make)(['initiative_id' => Initiative::factory()->inProject($this->project)->create()->id]);

    expect(listedIds($this->token, ['parent' => ' hub-1 ']))->toBe(['HUB-2'])
        ->and(listedIds($this->token, ['initiative' => $initiative->id]))->toBe(['HUB-4']);
});

test('text matches words in the title and description, and not in comments', function () {
    ($this->make)(['title' => 'Kettle leaks', 'description' => 'Plain']);
    ($this->make)(['title' => 'Plain', 'description' => 'The kettle drips']);
    Comment::factory()->for(($this->make)(['title' => 'Plain', 'description' => 'Plain']))->create(['body' => 'A kettle']);
    ($this->make)(['title' => 'Report', 'description' => 'Marker: sent report 123']);
    ($this->make)(['title' => 'Report', 'description' => 'Marker: sent report 12']);
    Issue::factory()->inProject(Project::factory()->create(['key' => 'SHED']))->create(['title' => 'Kettle', 'description' => 'Plain']);

    expect(listedIds($this->token, ['text' => 'kettles']))->toBe(['HUB-1', 'HUB-2', 'SHED-1'])
        ->and(listedIds($this->token, ['text' => 'kettle', 'project' => 'HUB']))->toBe(['HUB-1', 'HUB-2'])
        ->and(listedIds($this->token, ['text' => '"sent report 12"']))->toBe(['HUB-5'])
        ->and(listedIds($this->token, ['text' => 'HUB-1']))->toBe([]);
});

test('ids are read in any case, and those with no issue are listed', function () {
    ($this->make)();
    Issue::factory()->inProject($this->project)->withStatus(IssueStatus::Done)->create();
    Issue::factory()->inProject(Project::factory()->create(['key' => 'SHED']))->create();

    $given = [' hub-1 ', 'HUB-1', 'hub-001', 'Hub-2', 'shed-1', 'hub-9', 'abc-1', 'hub-99999999999999999999'];
    $all = toolData($this->token, 'list_issues', ['ids' => $given]);

    expect(array_column($all['issues'], 'id'))->toBe(['HUB-1', 'HUB-2', 'SHED-1'])
        ->and($all['missing_ids'])->toBe(['HUB-9', 'ABC-1', 'HUB-99999999999999999999'])
        // One that another filter leaves out exists, so it isn't missing.
        ->and(toolData($this->token, 'list_issues', ['ids' => ['HUB-1', 'HUB-2'], 'statuses' => ['Done']]))
        ->toMatchArray(['total' => 1, 'missing_ids' => []])
        ->and(toolData($this->token, 'list_issues', ['ids' => ['HUB-9']]))
        ->toMatchArray(['total' => 0, 'issues' => [], 'missing_ids' => ['HUB-9']]);
});

test('fifty ids come back on one page', function () {
    Issue::factory()->count(51)->inProject($this->project)->create();
    $ids = array_map(fn (int $number): string => "HUB-{$number}", range(1, 50));

    $reply = toolData($this->token, 'list_issues', ['ids' => [...$ids, 'hub-1']]);

    expect(array_column($reply['issues'], 'id'))->toBe($ids)
        ->and($reply['next_cursor'])->toBeNull();
});

test('a title has to be exact, apart from spaces at its ends', function () {
    ($this->make)(['title' => 'Weekly report']);
    ($this->make)(['title' => 'weekly report']);
    ($this->make)(['title' => 'Weekly report two']);
    ($this->make)(['title' => 'Weekly  report']);

    expect(listedIds($this->token, ['title' => '  Weekly report ']))->toBe(['HUB-1']);
});

test('created since includes that second', function (string $since, array $expected) {
    foreach (['2026-12-17 23:59:59', '2026-12-18 00:00:00', '2026-12-18 09:29:59', '2026-12-18 09:30:00'] as $at) {
        ($this->make)(['created_at' => $at]);
    }

    expect(listedIds($this->token, ['created_since' => $since]))->toBe($expected);
})->with([
    'a time' => ['2026-12-18T09:30:00Z', ['HUB-4']],
    'without seconds' => ['2026-12-18T09:30Z', ['HUB-4']],
    'an offset' => ['2026-12-18T20:30:00+11:00', ['HUB-4']],
    'a fraction' => [' 2026-12-18T09:30:00.750Z ', ['HUB-4']],
    'a date' => ['2026-12-18', ['HUB-2', 'HUB-3', 'HUB-4']],
]);

test('issues sort by priority with the most urgent first and none last, or by age', function () {
    $priorities = [
        IssuePriority::None, IssuePriority::Low, IssuePriority::Medium, IssuePriority::High, IssuePriority::Urgent,
        IssuePriority::Urgent, IssuePriority::None,
    ];

    // All in the same second, so the id settles their age.
    foreach ($priorities as $priority) {
        ($this->make)(['priority' => $priority]);
    }

    // Made last, and older than the rest.
    ($this->make)(['priority' => IssuePriority::Urgent, 'created_at' => now()->subDay()]);

    $byPriority = askHubTool($this->token, 'list_issues', ['sort' => 'priority'])->json('result');

    expect($byPriority['content'][0]['text'])->toBe('8 issues, most urgent first.')
        ->and(array_column($byPriority['structuredContent']['issues'], 'id'))
        ->toBe(['HUB-8', 'HUB-5', 'HUB-6', 'HUB-4', 'HUB-3', 'HUB-2', 'HUB-1', 'HUB-7'])
        ->and(listedIds($this->token))->toBe(['HUB-8', 'HUB-1', 'HUB-2', 'HUB-3', 'HUB-4', 'HUB-5', 'HUB-6', 'HUB-7'])
        ->and(listedIds($this->token, ['sort' => 'newest']))->toBe(array_reverse(listedIds($this->token)))
        ->and(askHubTool($this->token, 'list_issues', ['sort' => 'newest'])->json('result.content.0.text'))->toBe('8 issues, newest first.');
});

test('pages give every issue once, also when one leaves the list in between', function (string $sort) {
    // Times and priorities out of step with the ids, with several issues to a second.
    foreach (range(0, 52) as $i) {
        Issue::factory()->inProject($this->project)->withStatus(IssueStatus::Todo)->create([
            'priority' => IssuePriority::from($i % 5),
            'created_at' => now()->subSeconds(($i * 7) % 11),
        ]);
    }

    $expected = Issue::query()->get()->sortBy(fn (Issue $issue): array => match ($sort) {
        'priority' => [$issue->priority->value ?: 5, $issue->created_at?->getTimestamp(), $issue->id],
        'oldest' => [$issue->created_at?->getTimestamp(), $issue->id],
        'newest' => [-$issue->created_at?->getTimestamp(), -$issue->id],
    })->map(fn (Issue $issue): string => "HUB-{$issue->number}")->values()->all();

    $arguments = ['sort' => $sort, 'statuses' => ['Todo']];
    $result = askHubTool($this->token, 'list_issues', $arguments)->json('result');
    $first = $result['structuredContent'];

    expect($result['content'][0]['text'])->toEndWith('There are more: call again with next_cursor as cursor.')
        ->and($first['total'])->toBe(53)
        ->and($first['issues'])->toHaveCount(50)
        ->and(everyPage($this->token, $arguments))->toBe($expected)
        ->and(toolData($this->token, 'list_issues', [...$arguments, 'cursor' => $first['next_cursor']])['total'])->toBe(53);

    Issue::query()->where('number', (int) substr($expected[0], 4))->update(['status' => IssueStatus::Done]);

    expect(everyPage($this->token, $arguments, $first['next_cursor']))->toBe(array_slice($expected, 50));
})->with(['oldest', 'newest', 'priority']);

test('the next page starts in the same place when the last issue given is re-prioritised', function (IssuePriority $moved) {
    foreach (range(1, 60) as $i) {
        ($this->make)(['priority' => $i <= 55 ? IssuePriority::High : IssuePriority::Low]);
    }

    $first = toolData($this->token, 'list_issues', ['sort' => 'priority']);
    Issue::query()->where('number', 50)->update(['priority' => $moved]);
    $rest = everyPage($this->token, ['sort' => 'priority'], $first['next_cursor']);

    // Moved down it comes again, where it now belongs. Nothing else does, and nothing is skipped.
    $again = $moved === IssuePriority::None ? ['HUB-50'] : [];

    expect($rest)->toBe([...array_map(fn (int $number): string => "HUB-{$number}", range(51, 60)), ...$again]);
})->with([IssuePriority::Urgent, IssuePriority::None]);

test('every filter together leaves out what any one of them would, and no match says so', function () {
    $ready = Label::factory()->create(['name' => 'Ready']);
    $blocked = Label::factory()->create(['name' => 'Blocked']);
    $initiative = Initiative::factory()->inProject($this->project)->create();
    $parent = ($this->make)();
    $shed = Project::factory()->create(['key' => 'SHED']);

    // An issue that every filter keeps, but for what's given.
    $make = function (array $attributes = [], ?array $labels = null, ?Project $project = null) use ($ready, $initiative, $parent): string {
        $issue = Issue::factory()->inProject($project ?? $this->project)->create([
            'status' => IssueStatus::Todo, 'title' => 'Kettle leaks', 'description' => 'It drips',
            'parent_id' => $parent->id, 'initiative_id' => $initiative->id, ...$attributes,
        ]);
        $issue->labels()->attach(array_column($labels ?? [$ready], 'id'));

        return $issue->identifier();
    };

    // One for each of statuses and status_types to keep.
    $wanted = [$make(), $make(['status' => IssueStatus::Backlog])];
    // Then one for each filter that only it leaves out.
    $others = [
        $make(project: $shed),
        $make(['status' => IssueStatus::Done]),
        $make(labels: []),
        $make(labels: [$ready, $blocked]),
        $make(['parent_id' => null]),
        $make(['initiative_id' => null]),
        $make(['description' => 'Plain']),
        $make(['title' => 'Another kettle']),
        $make(['created_at' => '2026-12-19 23:59:59']),
    ];
    $unlisted = $make();

    $arguments = [
        'project' => 'HUB', 'statuses' => ['Todo'], 'status_types' => ['backlog'], 'labels' => ['Ready'],
        'without_labels' => ['Blocked'], 'parent' => 'HUB-1', 'initiative' => $initiative->id, 'text' => 'drips',
        'ids' => [...$wanted, ...$others], 'title' => 'Kettle leaks', 'created_since' => '2026-12-20', 'sort' => 'newest',
    ];
    $expected = array_reverse($wanted);

    expect(listedIds($this->token, $arguments))->toBe($expected)
        // statuses and status_types are one filter between them, so only without both does a Done one come.
        ->and(listedIds($this->token, Arr::except($arguments, ['statuses', 'status_types'])))->toContain($others[1])
        ->and(listedIds($this->token, Arr::except($arguments, 'ids')))->toContain($unlisted);

    foreach (array_keys(Arr::except($arguments, 'sort')) as $filter) {
        expect(listedIds($this->token, Arr::except($arguments, $filter)))->not->toBe($expected, $filter);
    }

    $none = askHubTool($this->token, 'list_issues', [...$arguments, 'title' => 'Nothing'])->json('result');

    expect($none['content'][0]['text'])->toBe('No issues match.')
        ->and($none['structuredContent'])->toBe(['total' => 0, 'issues' => [], 'missing_ids' => [], 'next_cursor' => null]);
});

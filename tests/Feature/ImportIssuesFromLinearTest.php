<?php

use App\Actions\Issues\AddComment;
use App\Actions\Issues\AddIssueLabels;
use App\Actions\Issues\ChangeIssueDescription;
use App\Actions\Issues\ChangeIssueInitiative;
use App\Actions\Issues\ChangeIssuePriority;
use App\Actions\Issues\ChangeIssueReporter;
use App\Actions\Issues\ChangeIssueStatus;
use App\Actions\Issues\ChangeIssueTitle;
use App\Actions\Issues\CreateIssue;
use App\Actions\Issues\LinkIssues;
use App\Actions\Issues\RemoveIssueLabels;
use App\Actions\Issues\SetIssueParent;
use App\Actions\Issues\UnlinkIssues;
use App\Actions\Labels\RetireLabel;
use App\Actions\Linear\ImportFromLinear;
use App\Enums\IssueLinkType;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Enums\Role;
use App\Models\Comment;
use App\Models\DescriptionVersion;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\IssueChange;
use App\Models\IssueLink;
use App\Models\IssueStatusChange;
use App\Models\Label;
use App\Models\LinearRecord;
use App\Models\Program;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

const FOOTER_END = '(adult) through Caitlin on Mon 5 Jan 2026 at 11:45am';

beforeEach(function () {
    $this->travelTo('2026-01-15 10:00:00');
    Sleep::fake();
    config(['hub.admin.email' => 'ada@example.com', 'services.linear.reporters' => 'Robin=robin@example.com, Sam=sam@example.com']);
    $this->ada = User::factory()->admin()->create(['name' => 'Ada Admin', 'email' => 'ada@example.com']);
});

/**
 * Import these issues of Linear's, with the teams Garden (GRDN) and Shed (SHED).
 *
 * @param  list<array<string, mixed>>  $issues
 * @param  list<array<string, mixed>>  $labels
 * @param  list<array<string, mixed>>  $projects
 */
function importIssues(array $issues, array $labels = [], array $projects = [], int $exitCode = 0): string
{
    fakeLinear([linearTeam('GRDN', 'Garden'), linearTeam('SHED', 'Shed')], $labels, projects: $projects, issues: $issues);

    return importFromLinear($exitCode);
}

/**
 * Import these and expect a refusal that saves nothing, and the same one in the same words an hour later.
 *
 * @param  list<array<string, mixed>>  $issues
 * @param  list<array<string, mixed>>  $labels
 */
function refusedImport(array $issues, array $labels = []): string
{
    $before = [rowsFromLinear(), peopleRows()];
    $output = importIssues($issues, $labels, exitCode: 1);

    expect($output)->toContain('Nothing was saved')
        ->and($output)->not->toContain('The database refused it')
        ->and([rowsFromLinear(), peopleRows()])->toBe($before);

    test()->travel(1)->hour();
    expect(importFromLinear(1))->toBe($output)
        ->and([rowsFromLinear(), peopleRows()])->toBe($before);

    return $output;
}

function hubIssue(string $identifier): Issue
{
    return Issue::findByIdentifier($identifier) ?? throw new RuntimeException("There's no {$identifier}.");
}

/**
 * An issue's history besides its status and description, as the field, the old value and the new one.
 *
 * @return list<array{string, string|null, string|null}>
 */
function importedHistory(string $identifier): array
{
    return hubIssue($identifier)->fieldChanges()->get()
        ->map(fn (IssueChange $change): array => [$change->field->value, $change->old_value, $change->new_value])
        ->all();
}

/**
 * Every link in Hub, such as `GRDN-1 blocks GRDN-2`, in order.
 *
 * @return list<string>
 */
function linksInHub(): array
{
    return IssueLink::query()->with(['issue.project', 'relatedIssue.project'])->get()
        ->map(fn (IssueLink $link): string => "{$link->issue->identifier()} {$link->type->value} {$link->relatedIssue->identifier()}")
        ->sort(SORT_NATURAL)->values()->all();
}

/**
 * Whether following these from any issue comes back to it.
 *
 * @param  list<array{int, int}>  $edges
 */
function goesRound(array $edges): bool
{
    $next = [];

    foreach ($edges as [$from, $to]) {
        $next[$from][] = $to;
    }

    foreach (array_keys($next) as $start) {
        $seen = [];
        $queue = $next[$start];

        while ($queue !== []) {
            $id = array_pop($queue);

            if ($id === $start) {
                return true;
            }

            if (! isset($seen[$id])) {
                $seen[$id] = true;
                array_push($queue, ...$next[$id] ?? []);
            }
        }
    }

    return false;
}

/**
 * Check everything Hub's own actions keep true of issues, in the database.
 */
function expectHubRulesToHold(): void
{
    $issues = Issue::query()->with(['project', 'initiative', 'reporter', 'labels.group', 'statusChanges', 'fieldChanges', 'descriptionVersions', 'outgoingLinks'])->orderBy('id')->get();
    $links = IssueLink::query()->orderBy('id')->get();

    // 1. A number is one issue's, and the counter is never behind.
    expect($issues->map(fn (Issue $issue): string => $issue->identifier())->duplicates()->all())->toBe([]);

    foreach ($issues as $issue) {
        $name = $issue->identifier();
        expect($issue->project->last_issue_number)->toBeGreaterThanOrEqual($issue->number, $name);

        // 2. The newest of each history is what the issue has.
        expect($issue->descriptionVersions->last()?->body)->toBe($issue->description, $name)
            ->and($issue->descriptionVersions->pluck('version')->all())->toBe(range(1, $issue->descriptionVersions->count()), $name)
            ->and($issue->statusChanges->last()?->to_status)->toBe($issue->status, $name)
            ->and($issue->statusChanges->first()->from_status)->toBeNull($name);

        // 3. Duplicate exactly when there's an original, and only one.
        expect($issue->outgoingLinks->where('type', IssueLinkType::DuplicateOf)->count())->toBe($issue->status === IssueStatus::Duplicate ? 1 : 0, $name);

        // 5. One label at most from a pick-one group.
        expect($issue->labels->filter(fn (Label $label): bool => $label->group?->isPickOne() === true)->duplicates('label_group_id')->all())->toBe([], $name);

        // 6. The initiative is in the issue's project.
        expect($issue->initiative?->project_id ?? $issue->project_id)->toBe($issue->project_id, $name);

        // 7. What changed is in the history.
        $latest = $issue->fieldChanges->keyBy(fn (IssueChange $change): string => $change->field->value)->map->new_value;
        $now = ['title' => $issue->title, 'priority' => $issue->priority->label(), 'reporter' => $issue->reporter->name, 'initiative' => $issue->initiative?->name];

        foreach (array_intersect_key($now, $latest->all()) as $field => $value) {
            expect($latest[$field])->toBe($value, "{$name} {$field}");
        }
    }

    // 4. Related links go from the lower id, and nothing goes round.
    $edges = fn (IssueLinkType $type): array => $links->where('type', $type)->map(fn (IssueLink $link): array => [$link->issue_id, $link->related_issue_id])->values()->all();
    expect(array_filter($edges(IssueLinkType::Related), fn (array $edge): bool => $edge[0] >= $edge[1]))->toBe([])
        ->and(goesRound($edges(IssueLinkType::Blocks)))->toBeFalse()
        ->and(goesRound($edges(IssueLinkType::DuplicateOf)))->toBeFalse()
        ->and(goesRound($issues->whereNotNull('parent_id')->map(fn (Issue $issue): array => [$issue->id, $issue->parent_id])->values()->all()))->toBeFalse();

    // 7. Everything kept has its actor.
    foreach ([Issue::class, IssueStatusChange::class, IssueChange::class, IssueLink::class, DescriptionVersion::class] as $model) {
        expect($model::query()->with('actor')->get()->every(fn (Model $row): bool => $row->getRelation('actor') !== null))->toBeTrue($model);
    }
}

/**
 * What has to be true after every import that succeeds.
 */
function expectTheImportToHold(): void
{
    expectHubRulesToHold();
    expectASecondRunToChangeNothing();
}

/**
 * An issue made in Hub, with the whole of its history.
 */
function madeInHub(string $project = 'GRDN', string $title = 'Made in Hub'): Issue
{
    return app(CreateIssue::class)->handle(test()->ada, Project::query()->where('key', $project)->sole(), test()->ada, $title);
}

describe('a first import', function () {
    test('brings every field across, and the report names no title or text', function () {
        Program::factory()->create(['name' => 'Caitlin']);
        Program::factory()->create(['name' => 'Capture processor']);

        $output = importIssues(
            [
                linearIssue('GRDN-25', [
                    'title' => '  Mend the Zanzibar gate ', 'description' => "Zanzibar\r\n\r\nline two  \n", 'priority' => 2.0, 'number' => 25.0,
                    'project' => ['id' => 'project-Pond liner'], 'createdAt' => '2024-01-02T03:04:05.999Z', 'updatedAt' => '2024-02-03T04:05:06.999Z',
                    'startedAt' => '2024-01-10T00:00:00.500Z', 'completedAt' => '2024-01-20T00:00:00.000Z',
                ], 'Done', ['label-Leak', 'label-Robin'], [linearRelation('GRDN-25', 'blocks', 'SHED-1')], 'GRDN-33'),
                linearIssue('GRDN-33', ['description' => null, 'createdAt' => '2024-06-01T00:00:00.000Z'], 'In Progress', ['label-voice-memo']),
                linearIssue('SHED-1', ['description' => 'Sent by Sam '.FOOTER_END], 'Triage'),
                linearIssue('GRDN-7', ['trashed' => true]),
                linearIssue('GRDN-34', ['trashed' => true]),
                linearIssue('ROAD-4'),
            ],
            [linearLabel('Leak'), linearLabel('voice-memo'), linearGroup('Reporter'), linearLabel('Robin', group: 'group-Reporter')],
            [linearProject('Pond liner')],
        );

        expect($output)->toBe(<<<'TEXT'
            Bringing Linear's teams, labels, projects and issues into the database factory_hub_testing.
            Read from Linear: 2 teams, 4 labels and groups, 1 project, 6 issues.

            Projects: 2 made, 0 changed, 0 unchanged, 0 skipped.
             made: Garden (GRDN)
             made: Shed (SHED)
            Label groups: 0 made, 0 changed, 0 unchanged, 1 skipped.
             skipped: Reporter (the reporter is a person in Hub)
            Labels: 2 made, 0 changed, 0 unchanged, 1 skipped.
             made: Leak
             made: voice-memo
             skipped: a label in Reporter (the reporter is a person in Hub)
            Initiatives: 1 made, 0 changed, 0 unchanged, 0 skipped.
             made: Pond liner (GRDN)
            Issues: 3 made, 0 changed, 0 unchanged, 3 skipped.
             made in GRDN: 2, from GRDN-25 to GRDN-33
             made in SHED: 1, SHED-1
             skipped: GRDN-7, GRDN-34 (in Linear's trash)
             skipped: ROAD-4 (the team isn't among those Linear gave)
            Links: 1 made, 0 removed, 0 unchanged.
            Reporters: 1 from a label, 1 from a footer, 1 by default.
            Made by: 1 by Caitlin, 1 by the capture processor, 1 by you.

            Done.
            TEXT);

        $gate = hubIssue('GRDN-25');
        $version = $gate->descriptionVersions()->sole();
        $move = $gate->statusChanges()->sole();

        expect($gate->only('title', 'description', 'status', 'priority'))->toBe([
            'title' => 'Mend the Zanzibar gate', 'description' => "Zanzibar\n\nline two", 'status' => IssueStatus::Done, 'priority' => IssuePriority::High,
        ])
            ->and($gate->reporter->only('name', 'email', 'role'))->toBe(['name' => 'Robin', 'email' => 'robin@example.com', 'role' => Role::Member])
            ->and($gate->actor->is($this->ada))->toBeTrue()
            ->and($gate->initiative->name)->toBe('Pond liner')
            ->and($gate->labels->pluck('name')->all())->toBe(['Leak'])
            ->and($gate->parent->identifier())->toBe('GRDN-33')
            ->and(linksInHub())->toBe(['GRDN-25 blocks SHED-1'])
            // Linear's times, after the labels, the parent and the links were saved.
            ->and(array_map(fn (?CarbonInterface $time): ?string => $time?->toDateTimeString(), $gate->only('created_at', 'updated_at', 'started_at', 'completed_at')))->toBe([
                'created_at' => '2024-01-02 03:04:05', 'updated_at' => '2024-02-03 04:05:06', 'started_at' => '2024-01-10 00:00:00', 'completed_at' => '2024-01-20 00:00:00',
            ])
            ->and($version->only('version', 'body'))->toBe(['version' => 1, 'body' => "Zanzibar\n\nline two"])
            ->and($version->created_at->toDateTimeString())->toBe('2026-01-15 10:00:00')
            ->and([$move->from_status, $move->to_status])->toBe([null, IssueStatus::Done])
            ->and($move->created_at->toDateTimeString())->toBe('2026-01-15 10:00:00')
            ->and(IssueChange::query()->count())->toBe(0);

        $memo = hubIssue('GRDN-33');
        expect($memo->actor->actorName())->toBe('Capture processor')
            ->and($memo->description)->toBeNull()
            ->and($memo->started_at)->toBeNull()
            // The program didn't move it, so it isn't the one working on it.
            ->and($memo->lastMovedToInProgressBy()->is($this->ada))->toBeTrue()
            ->and($memo->descriptionVersions()->sole()->actor->is($this->ada))->toBeTrue()
            ->and(hubIssue('SHED-1')->actor->actorName())->toBe('Caitlin')
            ->and(hubIssue('SHED-1')->reporter->name)->toBe('Sam')
            ->and(hubIssue('SHED-1')->updated_at->toDateTimeString())->toBe('2025-04-05 06:07:08')
            // The oldest was made first.
            ->and(Issue::query()->orderBy('id')->pluck('number')->all())->toBe([25, 33, 1]);
        expectTheImportToHold();
    });

    test('has every status, and tells In Progress from In Review', function () {
        $issues = array_map(
            fn (IssueStatus $status, int $index): array => linearIssue('GRDN-'.($index + 1), relations: $status === IssueStatus::Duplicate ? [linearRelation('GRDN-8', 'duplicate', 'GRDN-1')] : [], status: $status->label()),
            IssueStatus::cases(),
            array_keys(IssueStatus::cases()),
        );
        $issues[3]['state']['name'] = ' in PROGRESS ';

        importIssues($issues);

        expect(Issue::query()->orderBy('number')->get()->map->status->all())->toBe(IssueStatus::cases());
        expectTheImportToHold();
    });

    test('is refused for a status Hub does not have, with a line for each', function () {
        $output = refusedImport([
            linearIssue('GRDN-9', ['state' => ['name' => 'Parked', 'type' => 'started']]),
            linearIssue('GRDN-10', ['state' => ['name' => 'Parked', 'type' => 'started']]),
            linearIssue('GRDN-3', ['state' => ['name' => 'Done', 'type' => 'started']]),
        ]);

        expect($output)->toContain('Issues GRDN-9, GRDN-10: Hub has no status "Parked" (started).')
            ->and($output)->toContain('Issue GRDN-3: Hub has no status "Done" (started).');
    });

    test('is refused for a title that is too long, and never cuts it', function () {
        expect(refusedImport([linearIssue('GRDN-1', ['title' => str_repeat('Zanzibar', 32)]), linearIssue('GRDN-2', ['title' => str_repeat('é', 255)])]))
            ->toContain('Issue GRDN-1: the title is empty or longer than 255 characters.')
            ->not->toContain('GRDN-2')
            ->not->toContain('Zanzibar');
    });

    test('lists 20 identifiers for a reason, then how many more', function () {
        $output = importIssues(array_map(fn (int $number): array => linearIssue("GRDN-{$number}", ['trashed' => true]), range(1, 27)));

        expect($output)->toContain('GRDN-19, GRDN-20 and 7 more (in Linear\'s trash)')
            ->and($output)->toContain('Issues: 0 made, 0 changed, 0 unchanged, 27 skipped.');
        expectTheImportToHold();
    });
});

describe('numbers', function () {
    test('keep their gaps, and a new issue gets the next, after one in the trash too', function () {
        importIssues([linearIssue('GRDN-25'), linearIssue('GRDN-40'), linearIssue('GRDN-50', ['trashed' => true]), linearIssue('SHED-3')]);

        expect(Issue::query()->orderBy('id')->pluck('number')->all())->toBe([25, 40, 3]);
        expectTheImportToHold();
        expect(madeInHub()->number)->toBe(51)
            ->and(madeInHub('SHED')->number)->toBe(4);
    });

    test('never take the counter down', function () {
        Project::factory()->create(['key' => 'GRDN'])->raiseLastIssueNumber(90);

        importIssues([linearIssue('GRDN-25')]);

        expect(Project::findByKey('GRDN')->last_issue_number)->toBe(90);
        expectTheImportToHold();
    });

    test('raise the counter for an issue that is only ever in the trash, and that run says it is done', function () {
        importIssues([linearIssue('GRDN-25')]);

        expect(importIssues([linearIssue('GRDN-25'), linearIssue('GRDN-26', ['trashed' => true])]))->toEndWith('Done.')
            ->and(Project::findByKey('GRDN')->last_issue_number)->toBe(26);
        expectTheImportToHold();
    });

    test('that Hub gave an issue of its own are refused, even with the same title', function () {
        importIssues([]);
        madeInHub(title: 'Job GRDN-1');

        expect(refusedImport([linearIssue('GRDN-1'), linearIssue('GRDN-2')]))->toContain('Issue GRDN-1: Hub already has another issue with this number.')
            ->not->toContain('GRDN-2');
    });

    test('change with an issue that moves to another team, which keeps its comments, history and maker', function () {
        $projects = [linearProject('Pond liner', teams: ['GRDN', 'SHED'])];
        $inLiner = ['project' => ['id' => 'project-Pond liner']];
        importIssues([linearIssue('GRDN-5', $inLiner), linearIssue('SHED-8')], projects: $projects);
        $issue = hubIssue('GRDN-5');
        app(AddComment::class)->handle($this->ada, $issue, 'Soon.');

        $output = importIssues([linearIssue('SHED-9', ['id' => 'issue-GRDN-5', 'title' => 'Job GRDN-5', 'description' => 'About GRDN-5.', ...$inLiner]), linearIssue('SHED-8')], projects: $projects);

        $moved = hubIssue('SHED-9');
        expect($output)->toContain('Issue GRDN-5 is SHED-9 now.')
            ->and($output)->toContain('changed: SHED-9 (number, initiative)')
            ->and($moved->id)->toBe($issue->id)
            ->and($moved->comments()->count())->toBe(1)
            ->and($moved->initiative->project->key)->toBe('SHED')
            ->and($moved->statusChanges()->count())->toBe(1)
            ->and(Project::findByKey('GRDN')->last_issue_number)->toBe(5)
            ->and(Project::findByKey('SHED')->last_issue_number)->toBe(9);
        expectTheImportToHold();
    });

    test('can be taken by one that moves once another has moved away from them, and by a new one', function () {
        importIssues([linearIssue('GRDN-1'), linearIssue('SHED-1'), linearIssue('GRDN-2')]);
        [$one, $two, $three] = [hubIssue('GRDN-1')->id, hubIssue('SHED-1')->id, hubIssue('GRDN-2')->id];
        $newest = max($one, $two, $three);

        importIssues([
            linearIssue('SHED-1', ['id' => 'issue-GRDN-1']), linearIssue('GRDN-2', ['id' => 'issue-SHED-1']),
            linearIssue('SHED-2', ['id' => 'issue-GRDN-2']), linearIssue('GRDN-1', ['id' => 'new']),
        ]);

        expect(hubIssue('SHED-1')->id)->toBe($one)
            ->and(hubIssue('GRDN-2')->id)->toBe($two)
            ->and(hubIssue('SHED-2')->id)->toBe($three)
            ->and(hubIssue('GRDN-1')->id)->toBeGreaterThan($newest);
        expectTheImportToHold();
    });

    test('can pass from the last of more than 200 issues to the first', function () {
        $import = function (array $moves = []): void {
            $issues = array_map(fn (int $number): array => linearIssue("GRDN-{$number}", ['description' => null, ...$moves["issue-GRDN-{$number}"] ?? []]), range(1, 203));
            // All on one page, which is quicker.
            fakeLinear([linearTeam('GRDN', 'Garden'), linearTeam('SHED', 'Shed')], instead: fn (string $list) => $list !== 'issues' ? null : Http::response([
                'data' => ['issues' => ['nodes' => $issues, 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]]],
            ]));
            importFromLinear();
        };
        $import();
        [$first, $last] = [Issue::query()->orderBy('id')->firstOrFail(), Issue::query()->orderByDesc('id')->firstOrFail()];
        $from = array_flip(LinearRecord::idsOf(Issue::class));

        $import([
            $from[$first->id] => ['number' => $last->number],
            $from[$last->id] => ['number' => 1, 'team' => ['id' => 'team-SHED', 'key' => 'SHED']],
        ]);

        expect(Issue::query()->count())->toBe(203)
            ->and(hubIssue("GRDN-{$last->number}")->id)->toBe($first->id)
            ->and(hubIssue('SHED-1')->id)->toBe($last->id);
        expectTheImportToHold();
    });

    test('that an issue had before it moved to another team are never given out again', function () {
        Project::factory()->create(['key' => 'POND']);

        importIssues([
            linearIssue('GRDN-3'),
            linearIssue('SHED-1', ['previousIdentifiers' => ['GRDN-8', 'GRDN-2', 'ROAD-9', 'pond-4']]),
            linearIssue('SHED-2', ['trashed' => true, 'previousIdentifiers' => ['GRDN-12']]),
            linearIssue('ROAD-1', ['previousIdentifiers' => ['SHED-6']]),
            linearIssue('SHED-3', ['previousIdentifiers' => ['', 'GRDN', 'GRDN-', 'GRDN-x', '-50', 'GRDN-50 ', 'GRDN-99999999999999999999', "GRDN-50\0"]]),
        ]);

        expect(Project::query()->orderBy('key')->pluck('last_issue_number', 'key')->all())->toBe(['GRDN' => 12, 'POND' => 4, 'SHED' => 6]);
        expectTheImportToHold();
        expect(madeInHub()->number)->toBe(13);
    });

    test('that an issue had before never take the counter down, and a run that only raises it says it is done', function () {
        importIssues([linearIssue('GRDN-9'), linearIssue('SHED-1', ['previousIdentifiers' => ['GRDN-4']])]);
        expect(Project::findByKey('GRDN')->last_issue_number)->toBe(9);
        expectTheImportToHold();

        expect(importIssues([linearIssue('GRDN-9'), linearIssue('SHED-1', ['previousIdentifiers' => ['GRDN-4', 'GRDN-10']])]))->toEndWith('Done.')
            ->and(Project::findByKey('GRDN')->last_issue_number)->toBe(10);
        expectTheImportToHold();
    });

    test('are refused to one that moves onto a number another keeps', function () {
        importIssues([linearIssue('GRDN-1')]);
        madeInHub('SHED');

        expect(refusedImport([linearIssue('SHED-1', ['id' => 'issue-GRDN-1'])]))->toContain('Issue SHED-1: Hub already has another issue with this number.');
    });
});

describe('a later run', function () {
    beforeEach(function () {
        $this->labels = [linearLabel('Leak'), linearLabel('Drip'), linearGroup('Reporter'), linearLabel('Robin', group: 'group-Reporter')];
        $this->projects = [linearProject('Pond liner'), linearProject('New roof')];
        $this->old = ['project' => ['id' => 'project-Pond liner']];
        importIssues([linearIssue('GRDN-1', $this->old, labels: ['label-Leak']), linearIssue('GRDN-2')], $this->labels, $this->projects);
        $this->travel(1)->hour();
    });

    test('brings across what changed in Linear, though its time stands still, and keeps it in the history', function (array $changes, string $field, ?array $history) {
        $output = importIssues([linearIssue('GRDN-1', [...$this->old, 'labelIds' => ['label-Leak'], ...$changes]), linearIssue('GRDN-2')], $this->labels, $this->projects);

        $issue = hubIssue('GRDN-1');
        expect($output)->toContain("changed: GRDN-1 ({$field})")
            ->and($output)->toContain('Issues: 0 made, 1 changed, 1 unchanged, 0 skipped.')
            ->and(importedHistory('GRDN-1'))->toBe($history ?? [])
            ->and($issue->fieldChanges()->get()->every(fn (IssueChange $change): bool => $change->actor->is($this->ada) && $change->created_at->toDateTimeString() === '2026-01-15 11:00:00'))->toBeTrue()
            ->and($issue->statusChanges()->count())->toBe($field === 'status' ? 2 : 1)
            ->and($issue->descriptionVersions()->count())->toBe($field === 'description' ? 2 : 1)
            ->and($issue->updated_at->toDateTimeString())->toBe($changes['updatedAt'] ?? null ? '2025-05-05 00:00:00' : '2025-04-05 06:07:08');
        expectTheImportToHold();
    })->with([
        'title' => [['title' => 'New'], 'title', [['title', 'Job GRDN-1', 'New']]],
        'description' => [['description' => 'New.'], 'description', null],
        'no description' => [['description' => ''], 'description', null],
        'status' => [['state' => ['name' => 'In Review', 'type' => 'started']], 'status', null],
        'priority' => [['priority' => 1], 'priority', [['priority', 'No priority', 'Urgent']]],
        'another initiative' => [['project' => ['id' => 'project-New roof']], 'initiative', [['initiative', 'Pond liner', 'New roof']]],
        'no initiative' => [['project' => null], 'initiative', [['initiative', 'Pond liner', null]]],
        'labels' => [['labelIds' => ['label-Drip']], 'labels', [['label', 'Leak', null], ['label', null, 'Drip']]],
        'reporter' => [['labelIds' => ['label-Leak', 'label-Robin']], 'reporter', [['reporter', 'Ada Admin', 'Robin']]],
        'its time' => [['updatedAt' => '2025-05-05T00:00:00.000Z'], 'times', null],
        'when it was started' => [['startedAt' => '2025-05-05T00:00:00.000Z'], 'times', null],
        'its time and its title' => [['updatedAt' => '2025-05-05T00:00:00.000Z', 'title' => 'New'], 'title', [['title', 'Job GRDN-1', 'New']]],
    ]);

    test('has a line for each of 50 changed issues, then how many more', function () {
        $issues = fn (string $title): array => array_map(fn (int $number): array => linearIssue("SHED-{$number}", ['title' => $title]), range(1, 53));
        importIssues($issues('Old'), $this->labels, $this->projects);

        $output = importIssues($issues('New'), $this->labels, $this->projects);

        expect($output)->toContain("changed: SHED-50 (title)\n changed: and 3 more\n")
            ->and($output)->not->toContain('SHED-51');
        expectTheImportToHold();
    });

    test('needs no program for what Hub has already', function () {
        expect(importIssues([linearIssue('GRDN-1', $this->old, labels: ['label-Leak', 'label-voice-memo']), linearIssue('GRDN-2')], [...$this->labels, linearLabel('voice-memo')], $this->projects))
            ->toContain('Made by: 0 by Caitlin, 0 by the capture processor, 2 by you.');
        expectTheImportToHold();
    });

    test('puts back everything that was edited in Hub, which stays in the history', function () {
        $issue = hubIssue('GRDN-1');
        $sam = User::factory()->create(['name' => 'Sam']);
        app(ChangeIssueTitle::class)->handle($this->ada, $issue, 'Mine');
        app(ChangeIssueDescription::class)->handle($this->ada, $issue, 1, 'Mine.');
        app(ChangeIssueStatus::class)->handle($this->ada, $issue, IssueStatus::Done);
        app(ChangeIssuePriority::class)->handle($this->ada, $issue, IssuePriority::Low);
        app(ChangeIssueReporter::class)->handle($this->ada, $issue, $sam);
        app(ChangeIssueInitiative::class)->handle($this->ada, $issue, null);
        app(AddIssueLabels::class)->handle($this->ada, $issue, new Collection([Label::findByName('Drip')]));
        app(RemoveIssueLabels::class)->handle($this->ada, $issue, new Collection([Label::findByName('Leak')]));
        app(SetIssueParent::class)->handle($this->ada, $issue, hubIssue('GRDN-2'));
        $edits = count(importedHistory('GRDN-1'));

        expect(importFromLinear())->toContain('changed: GRDN-1 (title, description, status, priority, reporter, initiative, labels, parent)');

        $issue = hubIssue('GRDN-1');
        expect($issue->only('title', 'description', 'status', 'priority', 'parent_id', 'completed_at', 'started_at'))->toBe([
            'title' => 'Job GRDN-1', 'description' => 'About GRDN-1.', 'status' => IssueStatus::Todo, 'priority' => IssuePriority::None,
            'parent_id' => null, 'completed_at' => null, 'started_at' => null,
        ])
            ->and($issue->reporter->is($this->ada))->toBeTrue()
            ->and($issue->initiative->name)->toBe('Pond liner')
            ->and($issue->labels->pluck('name')->all())->toBe(['Leak'])
            ->and($issue->updated_at->toDateTimeString())->toBe('2025-04-05 06:07:08')
            ->and($issue->descriptionVersions()->pluck('body')->all())->toBe(['About GRDN-1.', 'Mine.', 'About GRDN-1.'])
            ->and($issue->statusChanges()->get()->map->to_status->all())->toBe([IssueStatus::Todo, IssueStatus::Done, IssueStatus::Todo])
            ->and(array_slice(importedHistory('GRDN-1'), $edits))->toBe([
                ['title', 'Mine', 'Job GRDN-1'], ['priority', 'Low', 'No priority'], ['reporter', 'Sam', 'Ada Admin'], ['initiative', null, 'Pond liner'],
                ['label', 'Drip', null], ['label', null, 'Leak'], ['parent', 'GRDN-2', null],
            ]);
        expectTheImportToHold();
    });

    test('leaves one that has gone, is in the trash or is in a team Linear did not give, with a note', function (array $after, string $note) {
        $rows = Arr::except(rowsFromLinear(), 'linear_records');

        expect(importIssues([linearIssue('GRDN-1', $this->old, labels: ['label-Leak']), ...$after], $this->labels, $this->projects))->toContain("Issue GRDN-2: {$note} Left as it is.")
            ->and(Arr::except(rowsFromLinear(), 'linear_records'))->toBe($rows);
        expectTheImportToHold();

        // And it's brought in line again once it's back.
        importIssues([linearIssue('GRDN-1', $this->old, labels: ['label-Leak']), linearIssue('GRDN-2', ['title' => 'Back'])], $this->labels, $this->projects);
        expect(hubIssue('GRDN-2')->title)->toBe('Back')
            ->and(Issue::query()->count())->toBe(2);
        expectTheImportToHold();
    })->with([
        'gone' => [[], "not in Linear any more, or the key can't see it."],
        'in the trash' => [fn (): array => [linearIssue('GRDN-2', ['trashed' => true, 'title' => 'Zanzibar'])], "in Linear's trash now."],
        'in another team' => [fn (): array => [linearIssue('ROAD-1', ['id' => 'issue-GRDN-2'])], "in a team that isn't among those Linear gave."],
    ]);

    test('makes one again when it has gone from Hub, and leaves Hub\'s own alone', function () {
        $own = madeInHub();
        hubIssue('GRDN-1')->delete();

        $output = importFromLinear();

        expect($output)->toContain('made in GRDN: 1, GRDN-1')
            ->and($output)->not->toContain($own->identifier())
            ->and($own->fresh()->updated_at->equalTo($own->updated_at))->toBeTrue()
            ->and(LinearRecord::idsOf(Issue::class)['issue-GRDN-1'])->toBe(hubIssue('GRDN-1')->id);
        expectTheImportToHold();
    });

    test('takes the initiative away with a note when its project is in the trash', function () {
        $issues = [linearIssue('GRDN-1', $this->old, labels: ['label-Leak']), linearIssue('GRDN-2')];

        expect(importIssues($issues, $this->labels, [linearProject('Pond liner', ['trashed' => true])]))
            ->toContain("Issue GRDN-1: its project in Linear isn't an initiative here, so it has none.")
            ->and(importedHistory('GRDN-1'))->toBe([['initiative', 'Pond liner', null]]);
        expectTheImportToHold();
    });
});

describe('labels', function () {
    test('that are copies are one, and those left out or unknown are left off', function () {
        $output = importIssues([linearIssue('GRDN-1', labels: ['label-Leak', 'label-Leak-GRDN', 'label-Old', 'label-Nowhere'])], [
            linearLabel('Leak'), linearLabel('Leak', team: 'GRDN'), linearLabel('Old', ['retiredBy' => ['id' => 'person-1']]),
        ]);

        expect(hubIssue('GRDN-1')->labels->pluck('name')->all())->toBe(['Leak'])
            ->and($output)->toContain("Issue GRDN-1: a label that wasn't brought in was left off.");
        expectTheImportToHold();
    });

    test('that are retired in Hub, or in Linear since, or that Linear gives no more, stay on', function (array $after, bool $isRetiredInHub) {
        importIssues([linearIssue('GRDN-1', labels: ['label-Leak'])], [linearLabel('Leak')]);

        if ($isRetiredInHub) {
            app(RetireLabel::class)->handle(Label::findByName('Leak'));
        }

        $output = importIssues([linearIssue('GRDN-1', labels: ['label-Leak']), linearIssue('GRDN-2', labels: ['label-Leak'])], $after);

        expect($output)->toContain('Issues: 1 made, 0 changed, 1 unchanged, 0 skipped.')
            ->and($output)->not->toContain('left off')
            ->and(hubIssue('GRDN-1')->labels->pluck('name')->all())->toBe(['Leak'])
            ->and(hubIssue('GRDN-2')->labels->pluck('name')->all())->toBe(['Leak']);
        expectTheImportToHold();
    })->with([
        'retired in Hub' => [fn (): array => [linearLabel('Leak')], true],
        'retired in Linear' => [fn (): array => [linearLabel('Leak', ['retiredBy' => ['id' => 'person-1']])], false],
        'not given any more' => [[], false],
    ]);

    test('that are two from a pick-one group are refused, one of them retired too', function (bool $isRetired) {
        $labels = [linearGroup('Kind'), linearLabel('Leak', group: 'group-Kind'), linearLabel('Drip', group: 'group-Kind')];
        importIssues([], $labels);

        if ($isRetired) {
            app(RetireLabel::class)->handle(Label::findByName('Leak'));
        }

        expect(refusedImport([linearIssue('GRDN-1', labels: ['label-Leak', 'label-Drip'])], $labels))->toContain('Issue GRDN-1: An issue can have only one Kind label:');
    })->with([false, true]);

    test('can be several from a pick-any group', function () {
        importIssues([linearIssue('GRDN-1', labels: ['label-Spade', 'label-Fork'])], [
            linearGroup('Tool', ['groupType' => 'multiSelect']), linearLabel('Spade', group: 'group-Tool'), linearLabel('Fork', group: 'group-Tool'),
        ]);

        expect(hubIssue('GRDN-1')->labels->pluck('name')->sort()->values()->all())->toBe(['Fork', 'Spade']);
        expectTheImportToHold();
    });
});

describe('reporters', function () {
    beforeEach(function () {
        Program::factory()->create(['name' => 'Caitlin']);
        $this->reporterLabels = [linearGroup('Reporter'), linearLabel('Robin', group: 'group-Reporter'), linearLabel('Sam', ['retiredBy' => ['id' => 'person-1']], group: 'group-Reporter'), linearLabel('user-reported')];
    });

    test('are in the footer of a report, in every form it has', function (string $description) {
        $output = importIssues([linearIssue('GRDN-1', ['description' => $description])]);

        expect(hubIssue('GRDN-1')->reporter->email)->toBe('robin@example.com')
            ->and($output)->toContain('Reporters: 0 from a label, 1 from a footer, 0 by default.')
            ->and($output)->toContain('Made by: 1 by Caitlin, 0 by the capture processor, 0 by you.')
            ->and($output)->not->toContain('Notes:')
            ->and($output)->not->toContain('Robin');
        expectTheImportToHold();
    })->with([
        'alone' => ['Sent by Robin '.FOOTER_END],
        'in any case' => ['Sent by ROBIN '.FOOTER_END],
        'a bullet' => ["It leaks.\n\n* Sent by Robin ".FOOTER_END],
        'at the top, with Windows line endings' => ['Sent by Robin '.FOOTER_END."\r\n\r\nMore was added."],
        'with the app' => ['- Sent by Robin '.FOOTER_END.", from the app 9.9 (99) on a made-up phone\n\nMore."],
        'with the website' => ['Sent by Robin '.FOOTER_END.', from the website in a made-up browser. And more.'],
        'with a full stop' => ['Sent by Robin (child) through Caitlin on Sat 3 Jan 2026 at 9:05pm.'],
        'after some code' => ["```\nSent by Sam ".FOOTER_END."\n```\nSent by Robin ".FOOTER_END],
        'after a list with some code' => ["- Like this:\n  ```\n  Sent by Sam ".FOOTER_END."\n  ```\n\nSent by Robin ".FOOTER_END],
        'a bullet after one with some code' => ["- Like this:\n  ```\n  Sent by Sam ".FOOTER_END."\n  ```\n- Sent by Robin ".FOOTER_END],
        'in a bullet, after its code' => ["- ~~~\n  Sent by Sam ".FOOTER_END."\n  ~~~\n  Sent by Robin ".FOOTER_END],
        'after code in a list that never ends' => ["1. ```\n   Sent by Sam ".FOOTER_END."\n\nSent by Robin ".FOOTER_END],
    ]);

    test('are not in ordinary text, a quote or code', function (string $description, bool $isNearly) {
        $output = importIssues([linearIssue('GRDN-1', ['description' => $description])]);

        expect(hubIssue('GRDN-1')->reporter->is($this->ada))->toBeTrue()
            ->and(hubIssue('GRDN-1')->actor->is($this->ada))->toBeTrue()
            ->and(str_contains($output, "Issue GRDN-1: it has a line like a report's footer, but not in the form Hub knows, so it wasn't used."))->toBe($isNearly)
            ->and(User::query()->count())->toBe(1);
        expectTheImportToHold();
    })->with([
        'the words' => ['Reports sent through Caitlin should say who sent them.', false],
        'mid-line' => ['It says: Sent by Robin '.FOOTER_END, false],
        'a quote' => ['> Sent by Robin '.FOOTER_END, false],
        'a code block' => ["~~~\nSent by Robin ".FOOTER_END."\n~~~", false],
        'code in a bullet' => ["- The footer looks like this:\n  ```\n  Sent by Robin ".FOOTER_END."\n  ```", false],
        'code in a numbered list' => ["1. The footer looks like this:\n\n   ```text\n   Sent by Robin ".FOOTER_END."\n   ```\n2. More.", false],
        'code with tildes in a bullet' => ["* ~~~\n  Sent by Robin ".FOOTER_END."\n  ~~~", false],
        'code with tildes in a numbered list' => ["1. The footer:\n   ~~~\n   Sent by Robin ".FOOTER_END."\n   ~~~", false],
        'nearly one, in code in a bullet' => ["- The footer:\n  ```\n  Sent by Robin through Caitlin yesterday\n  ```", false],
        'indented code' => ['    Sent by Robin '.FOOTER_END, false],
        'nearly one' => ['Sent by Robin through Caitlin yesterday', true],
        'with a word run on' => ['Sent by Robin '.FOOTER_END.'ish', true],
    ]);

    test('are on a label first, a retired one too, and the footer is used only to compare', function () {
        $output = importIssues([
            linearIssue('GRDN-1', ['description' => 'Sent by Sam '.FOOTER_END], labels: ['label-Robin']),
            linearIssue('GRDN-2', ['description' => 'Sent by Robin '.FOOTER_END], labels: ['label-Robin']),
            linearIssue('GRDN-3', labels: ['label-Sam']),
            linearIssue('GRDN-4', labels: ['label-Sam', 'label-Robin']),
            linearIssue('GRDN-5', labels: ['label-user-reported']),
        ], $this->reporterLabels);

        expect(Issue::query()->orderBy('number')->get()->map(fn (Issue $issue): string => $issue->reporter->email)->all())
            ->toBe(['robin@example.com', 'robin@example.com', 'sam@example.com', 'robin@example.com', 'ada@example.com'])
            ->and($output)->toContain('Issue GRDN-1: its Reporter label and its footer name different people. Used the label.')
            ->and($output)->toContain('Issue GRDN-4: it names more than one reporter. Used the Reporter label with the lowest id.')
            ->and($output)->toContain("Issue GRDN-5: a report from Caitlin that names nobody, so it's from you.")
            ->and($output)->toContain('Reporters: 4 from a label, 0 from a footer, 1 by default.');
        expectTheImportToHold();
    });

    test('are found by address in any case and keep their names, and only those needed are added', function () {
        config(['services.linear.reporters' => ' robin = ROBIN@Example.com ,Rob=robin@example.com,Sam=sam@example.com']);
        $robin = User::factory()->create(['name' => 'Robin Red', 'email' => 'robin@example.com']);

        $output = importIssues([linearIssue('GRDN-1', ['description' => 'Sent by Rob '.FOOTER_END], labels: ['label-Robin'])], $this->reporterLabels);

        expect(hubIssue('GRDN-1')->reporter->is($robin))->toBeTrue()
            ->and($robin->fresh()->name)->toBe('Robin Red')
            ->and($output)->not->toContain('different people')
            ->and(User::query()->count())->toBe(2);
        expectTheImportToHold();
    });

    test('that LINEAR_REPORTERS does not have are refused, and no name is printed', function () {
        config(['services.linear.reporters' => 'Robin=robin@example.com']);

        expect(refusedImport([
            linearIssue('GRDN-8', ['description' => 'Sent by Zanzibar '.FOOTER_END], labels: ['label-Robin']),
            linearIssue('GRDN-3', labels: ['label-Sam']),
            linearIssue('GRDN-4', labels: ['label-Robin']),
        ], $this->reporterLabels))->toContain("Issues GRDN-3, GRDN-8: the Reporter label or footer names someone who isn't in LINEAR_REPORTERS.")
            ->not->toContain('Zanzibar')
            ->not->toContain('Sam')
            ->not->toContain('Robin')
            ->not->toContain('example.com');
    });

    test('have no name printed in a refusal of two labels from a group', function () {
        $labels = [linearGroup('Kind'), linearLabel('Robin', group: 'group-Kind'), linearLabel('Leak', group: 'group-Kind')];
        importIssues([], $labels);

        expect(refusedImport([linearIssue('GRDN-1', labels: ['label-Robin', 'label-Leak'])], [...$labels, linearGroup('Reporter'), linearLabel('Robin', ['id' => 'person'], group: 'group-Reporter')]))
            ->toContain('Issue GRDN-1: An issue can have only one Kind label: Leak and (a name in Reporter).')
            ->not->toContain('Robin');
    });

    test('are refused when the setting cannot be read, without quoting it', function (string $setting) {
        config(['services.linear.reporters' => $setting]);

        expect(refusedImport([linearIssue('GRDN-1')]))->toContain("LINEAR_REPORTERS isn't in the form Name=address, Name=address.")
            ->not->toContain('Zanzibar')
            ->not->toContain('example');
    })->with([
        'no address' => 'Zanzibar', 'an empty address' => 'Zanzibar=', 'no name' => '=zanzibar@example.com', 'not an address' => 'Zanzibar=example',
        'a name twice' => 'Zanzibar=a@example.com, zanzibar=b@example.com', 'a comma at the end' => 'Zanzibar=a@example.com,',
        'the wrong way round' => 'a@example.com=Zanzibar', 'an address for a name' => 'Zanzibar@example.com=a@example.com',
    ]);

    test('cannot be added by someone who is not an admin', function () {
        $this->ada->update(['role' => Role::Member]);

        expect(refusedImport([linearIssue('GRDN-1', labels: ['label-Robin']), linearIssue('GRDN-2', labels: ['label-Robin'])], $this->reporterLabels))
            ->toContain("Someone in LINEAR_REPORTERS couldn't be added. Check that HUB_ADMIN_EMAIL is an admin's.")
            ->not->toContain('robin@example.com');
    });

    test('and titles stay out of the output and the log when something fails', function (string $model, string $failure) {
        config(['services.linear.reporters' => 'Zanzibar=zanzibar@example.com']);
        $labels = [linearGroup('Reporter'), linearLabel('Zanzibar', group: 'group-Reporter')];
        $issue = linearIssue('GRDN-1', ['title' => 'Zanzibar', 'description' => 'Zanzibar Sent']);
        importIssues([linearIssue('GRDN-1')], $labels);
        $rows = rowsFromLinear();
        fakeLinear([linearTeam('GRDN', 'Garden'), linearTeam('SHED', 'Shed')], $labels, issues: [[...$issue, 'labelIds' => ['label-Zanzibar']], linearIssue('GRDN-2', ['title' => 'Zanzibar'])]);

        $isReached = false;
        Event::listen("eloquent.creating: {$model}", function () use ($failure, &$isReached): void {
            $isReached = true;
            $failure === 'database' ? DB::statement('insert into users (name, email) values (?, null)', ['Zanzibar']) : throw new RuntimeException('Broken.');
        });
        $output = '';
        $logged = loggedWithArguments(function () use ($failure, &$output): void {
            $failure === 'database' ? $output = importFromLinear(1) : rescue(fn () => app(ImportFromLinear::class)->handle());
        });

        expect($isReached)->toBeTrue()
            ->and($logged)->toHaveCount($failure === 'database' ? 0 : 1)
            ->and(Str::lower($output.implode('', $logged)))->not->toContain('zanzibar')
            ->and(rowsFromLinear())->toBe($rows)
            ->and(User::query()->count())->toBe(1);

        if ($failure === 'database') {
            expect($output)->toContain('The database refused it (');
        }
    })->with([User::class, Issue::class, IssueChange::class, IssueStatusChange::class, DescriptionVersion::class])->with(['database', 'unexpected']);
});

describe('who made an issue', function () {
    beforeEach(function () {
        $this->makerLabels = [linearLabel('User-Reported'), linearLabel('voice-memo')];
        $this->reports = [
            linearIssue('GRDN-1', ['description' => 'Sent by Robin '.FOOTER_END]),
            linearIssue('GRDN-2', labels: ['label-User-Reported']),
            linearIssue('GRDN-3', labels: ['label-voice-memo']),
            linearIssue('GRDN-4', labels: ['label-voice-memo', 'label-User-Reported']),
            linearIssue('GRDN-5'),
        ];
    });

    test('is Caitlin, the capture processor or the admin, and a later run never changes it', function () {
        Program::factory()->create(['name' => 'caitlin']);
        Program::factory()->create(['name' => 'Capture processor']);
        $makers = fn (): array => Issue::query()->with('actor')->orderBy('number')->get()->map(fn (Issue $issue): string => $issue->actor->actorName())->all();

        $output = importIssues($this->reports, $this->makerLabels);
        expect($makers())->toBe(['caitlin', 'caitlin', 'Capture processor', 'caitlin', 'Ada Admin'])
            ->and($output)->toContain('Made by: 3 by Caitlin, 1 by the capture processor, 1 by you.');
        expectTheImportToHold();

        $output = importIssues([linearIssue('GRDN-2'), linearIssue('GRDN-5', labels: ['label-voice-memo'])], $this->makerLabels);
        expect($makers())->toBe(['caitlin', 'caitlin', 'Capture processor', 'caitlin', 'Ada Admin'])
            ->and($output)->toContain('Made by: 1 by Caitlin, 0 by the capture processor, 1 by you.');
        expectTheImportToHold();
    });

    test('has to be in Hub, and is not made', function () {
        expect(refusedImport($this->reports, $this->makerLabels))
            ->toContain('Hub has no program called Caitlin. Make it with program:create.')
            ->toContain('Hub has no program called Capture processor. Make it with program:create.')
            ->and(Program::query()->count())->toBe(0);
    });
});

describe('parents', function () {
    test('come across whatever the order, and across projects', function () {
        importIssues([linearIssue('GRDN-1', parent: 'GRDN-2'), linearIssue('GRDN-2', parent: 'SHED-1'), linearIssue('SHED-1'), linearIssue('SHED-2', parent: 'SHED-1')]);

        expect(hubIssue('GRDN-1')->parent->identifier())->toBe('GRDN-2')
            ->and(hubIssue('GRDN-2')->parent->identifier())->toBe('SHED-1')
            ->and(hubIssue('SHED-2')->parent->identifier())->toBe('SHED-1')
            ->and(IssueChange::query()->count())->toBe(0);
        expectTheImportToHold();
    });

    test('follow Linear when they are added, changed and taken away, with the history on the sub-issue', function () {
        importIssues([linearIssue('GRDN-1'), linearIssue('GRDN-2')]);

        expect(importIssues([linearIssue('GRDN-1', parent: 'GRDN-2'), linearIssue('GRDN-2')]))->toContain('changed: GRDN-1 (parent)');
        expectTheImportToHold();
        importIssues([linearIssue('GRDN-1', parent: 'GRDN-3'), linearIssue('GRDN-2'), linearIssue('GRDN-3')]);
        expectTheImportToHold();
        importIssues([linearIssue('GRDN-1'), linearIssue('GRDN-2'), linearIssue('GRDN-3')]);

        expect(importedHistory('GRDN-1'))->toBe([['parent', null, 'GRDN-2'], ['parent', 'GRDN-2', 'GRDN-3'], ['parent', 'GRDN-3', null]])
            ->and(hubIssue('GRDN-1')->parent_id)->toBeNull()
            ->and(hubIssue('GRDN-1')->updated_at->toDateTimeString())->toBe('2025-04-05 06:07:08')
            ->and(importedHistory('GRDN-2'))->toBe([]);
        expectTheImportToHold();
    });

    test('that are swapped round are not taken for a loop', function () {
        importIssues([linearIssue('GRDN-1', parent: 'GRDN-2'), linearIssue('GRDN-2')]);
        importIssues([linearIssue('GRDN-1'), linearIssue('GRDN-2', parent: 'GRDN-1')]);

        expect(hubIssue('GRDN-2')->parent->identifier())->toBe('GRDN-1')
            ->and(hubIssue('GRDN-1')->parent_id)->toBeNull();
        expectTheImportToHold();
    });

    test('that were never brought in are left out with a note, and one in the trash since is kept', function () {
        expect(importIssues([linearIssue('GRDN-1', parent: 'GRDN-9'), linearIssue('GRDN-2', parent: 'GRDN-3'), linearIssue('GRDN-3'), linearIssue('GRDN-9', ['trashed' => true])]))
            ->toContain("Issue GRDN-1: its parent wasn't brought in, so it has none.");
        expectTheImportToHold();

        importIssues([linearIssue('GRDN-1'), linearIssue('GRDN-2', parent: 'GRDN-3'), linearIssue('GRDN-3', ['trashed' => true])]);
        expect(hubIssue('GRDN-2')->parent->identifier())->toBe('GRDN-3');
        expectTheImportToHold();
    });

    test('made in Hub for an issue of its own stay', function () {
        importIssues([linearIssue('GRDN-1')]);
        $own = madeInHub();
        app(SetIssueParent::class)->handle($this->ada, $own, hubIssue('GRDN-1'));

        importFromLinear();

        expect($own->fresh()->parent->identifier())->toBe('GRDN-1');
        expectTheImportToHold();
    });

    test('in a loop through an issue that is left as it is are refused', function () {
        importIssues([linearIssue('GRDN-1'), linearIssue('GRDN-2', parent: 'GRDN-1')]);

        expect(refusedImport([linearIssue('GRDN-1', parent: 'GRDN-2'), linearIssue('GRDN-2', ['trashed' => true])]))
            ->toContain('Issues GRDN-1, GRDN-2: the parents go round in a loop.');
    });

    test('in a loop are refused, but not one that only leads to it', function () {
        expect(refusedImport([linearIssue('GRDN-1', parent: 'GRDN-2'), linearIssue('GRDN-2', parent: 'GRDN-1'), linearIssue('GRDN-3', parent: 'GRDN-1')]))
            ->toContain('Issues GRDN-1, GRDN-2: the parents go round in a loop.')
            ->and(refusedImport([linearIssue('GRDN-1', parent: 'GRDN-1')]))->toContain('Issue GRDN-1: the parents go round in a loop.');
    });
});

describe('links', function () {
    test('of every kind come across once, across projects, and are remembered', function () {
        $output = importIssues([
            linearIssue('GRDN-1', relations: [linearRelation('GRDN-1', 'blocks', 'SHED-1'), linearRelation('GRDN-1', 'related', 'GRDN-2')]),
            linearIssue('GRDN-2', relations: [linearRelation('GRDN-2', 'related', 'GRDN-1'), linearRelation('GRDN-2', 'blocks', 'GRDN-1')]),
            linearIssue('SHED-1', relations: [linearRelation('SHED-1', 'similar', 'GRDN-2')]),
            linearIssue('SHED-2', status: 'Duplicate', relations: [linearRelation('SHED-2', 'duplicate', 'GRDN-1')]),
        ]);

        expect(linksInHub())->toBe(['GRDN-1 blocks SHED-1', 'GRDN-1 related GRDN-2', 'GRDN-2 blocks GRDN-1', 'GRDN-2 related SHED-1', 'SHED-2 duplicate_of GRDN-1'])
            ->and($output)->toContain('Links: 5 made, 0 removed, 0 unchanged.')
            ->and(LinearRecord::idsOf(IssueLink::class))->toHaveCount(6)
            ->and(IssueLink::query()->get()->every(fn (IssueLink $link): bool => $link->actor->is($this->ada) && $link->created_at->equalTo(now())))->toBeTrue()
            ->and(IssueChange::query()->count())->toBe(0);
        expectTheImportToHold();
    });

    test('added and removed in Linear follow, with the change on each end that Hub had, and no new time', function () {
        importIssues([linearIssue('GRDN-1'), linearIssue('GRDN-2')]);

        $output = importIssues([linearIssue('GRDN-1', relations: [linearRelation('GRDN-1', 'blocks', 'GRDN-2')]), linearIssue('GRDN-2'), linearIssue('GRDN-3', relations: [linearRelation('GRDN-3', 'blocks', 'GRDN-1')])]);
        expect($output)->toContain('Links: 2 made, 0 removed, 0 unchanged.')
            ->and($output)->toEndWith('Done.')
            ->and(importedHistory('GRDN-3'))->toBe([]);
        expectTheImportToHold();

        $output = importIssues([linearIssue('GRDN-1'), linearIssue('GRDN-2'), linearIssue('GRDN-3', relations: [linearRelation('GRDN-3', 'blocks', 'GRDN-1')])]);
        expect($output)->toContain('Links: 0 made, 1 removed, 1 unchanged.')
            ->and($output)->toEndWith('Done.')
            ->and(linksInHub())->toBe(['GRDN-3 blocks GRDN-1'])
            ->and(LinearRecord::idsOf(IssueLink::class))->toHaveCount(1)
            ->and(importedHistory('GRDN-1'))->toBe([['link', null, 'Blocks GRDN-2'], ['link', null, 'Blocked by GRDN-3'], ['link', 'Blocks GRDN-2', null]])
            ->and(importedHistory('GRDN-2'))->toBe([['link', null, 'Blocked by GRDN-1'], ['link', 'Blocked by GRDN-1', null]])
            ->and(hubIssue('GRDN-1')->updated_at->toDateTimeString())->toBe('2025-04-05 06:07:08');
        expectTheImportToHold();
    });

    test('that change their type or are turned round are replaced', function () {
        importIssues([linearIssue('GRDN-1', relations: [linearRelation('GRDN-1', 'blocks', 'GRDN-2', 'a')]), linearIssue('GRDN-2')]);
        importIssues([linearIssue('GRDN-1', relations: [linearRelation('GRDN-1', 'related', 'GRDN-2', 'a')]), linearIssue('GRDN-2')]);
        expect(linksInHub())->toBe(['GRDN-1 related GRDN-2']);
        expectTheImportToHold();

        importIssues([linearIssue('GRDN-1', relations: [linearRelation('GRDN-1', 'blocks', 'GRDN-2')]), linearIssue('GRDN-2')]);
        importIssues([linearIssue('GRDN-1'), linearIssue('GRDN-2', relations: [linearRelation('GRDN-2', 'blocks', 'GRDN-1')])]);
        expect(linksInHub())->toBe(['GRDN-2 blocks GRDN-1']);
        expectTheImportToHold();
    });

    test('that two of Linear\'s stand for stay until both have gone', function () {
        $one = linearRelation('GRDN-1', 'related', 'GRDN-2');
        $other = linearRelation('GRDN-2', 'related', 'GRDN-1');
        importIssues([linearIssue('GRDN-1', relations: [$one]), linearIssue('GRDN-2')]);

        expect(importIssues([linearIssue('GRDN-1', relations: [$one]), linearIssue('GRDN-2', relations: [$other])]))->toContain('Links: 0 made, 0 removed, 1 unchanged.');
        expectTheImportToHold();
        importIssues([linearIssue('GRDN-1'), linearIssue('GRDN-2', relations: [$other])]);
        expect(linksInHub())->toBe(['GRDN-1 related GRDN-2']);
        expectTheImportToHold();
        importIssues([linearIssue('GRDN-1'), linearIssue('GRDN-2')]);
        expect(linksInHub())->toBe([]);
        expectTheImportToHold();
    });

    test('removed in Hub are made again', function () {
        importIssues([linearIssue('GRDN-1', relations: [linearRelation('GRDN-1', 'blocks', 'GRDN-2')]), linearIssue('GRDN-2')]);
        app(UnlinkIssues::class)->handle($this->ada, hubIssue('GRDN-1'), IssueLinkType::Blocks, hubIssue('GRDN-2'));

        expect(importFromLinear())->toContain('Links: 1 made, 0 removed, 0 unchanged.')
            ->and(linksInHub())->toBe(['GRDN-1 blocks GRDN-2'])
            ->and(hubIssue('GRDN-2')->updated_at->toDateTimeString())->toBe('2025-04-05 06:07:08');
        expectTheImportToHold();
    });

    test('made in Hub stay, even once Linear had the same one and lost it', function () {
        importIssues([linearIssue('GRDN-1'), linearIssue('GRDN-2')]);
        app(LinkIssues::class)->handle($this->ada, hubIssue('GRDN-1'), IssueLinkType::Blocks, hubIssue('GRDN-2'));
        $id = IssueLink::query()->sole()->id;

        foreach ([[], [linearRelation('GRDN-1', 'blocks', 'GRDN-2')], []] as $relations) {
            importIssues([linearIssue('GRDN-1', relations: $relations), linearIssue('GRDN-2')]);
            expect(IssueLink::query()->sole()->id)->toBe($id)
                ->and(LinearRecord::idsOf(IssueLink::class))->toBe([]);
            expectTheImportToHold();
        }
    });

    test('to or from an issue that was not brought in are left out, with a note', function () {
        $output = importIssues([
            linearIssue('GRDN-1', relations: [linearRelation('GRDN-1', 'blocks', 'GRDN-8')]),
            linearIssue('GRDN-2', relations: [linearRelation('GRDN-2', 'related', 'GRDN-99')]),
            linearIssue('GRDN-3'),
            linearIssue('GRDN-8', ['trashed' => true], relations: [linearRelation('GRDN-8', 'blocks', 'GRDN-3')]),
        ]);

        expect($output)->toContain("Issues GRDN-1, GRDN-2, GRDN-3: a link to an issue that wasn't brought in was left out.")
            ->and(linksInHub())->toBe([]);
        expectTheImportToHold();
    });

    test('with an issue that is left as it is stay', function () {
        importIssues([linearIssue('GRDN-1', relations: [linearRelation('GRDN-1', 'blocks', 'GRDN-2')]), linearIssue('GRDN-2', relations: [linearRelation('GRDN-2', 'related', 'GRDN-1')])]);

        importIssues([linearIssue('GRDN-1'), linearIssue('GRDN-2', ['trashed' => true])]);

        expect(linksInHub())->toBe(['GRDN-1 blocks GRDN-2', 'GRDN-1 related GRDN-2']);
        expectTheImportToHold();
    });

    test('in a loop are refused, naming the issues', function (array $issues, string $problem) {
        expect(refusedImport($issues))->toContain($problem);
    })->with([
        'two' => [fn (): array => [
            linearIssue('GRDN-1', relations: [linearRelation('GRDN-1', 'blocks', 'GRDN-2')]),
            linearIssue('GRDN-2', relations: [linearRelation('GRDN-2', 'blocks', 'GRDN-1')]),
        ], 'Issues GRDN-1, GRDN-2: the blocks go round in a loop.'],
        'three, and one that only leads there' => [fn (): array => [
            linearIssue('GRDN-1', relations: [linearRelation('GRDN-1', 'blocks', 'GRDN-2')]),
            linearIssue('GRDN-2', relations: [linearRelation('GRDN-2', 'blocks', 'SHED-3')]),
            linearIssue('SHED-3', relations: [linearRelation('SHED-3', 'blocks', 'GRDN-1')]),
            linearIssue('GRDN-4', relations: [linearRelation('GRDN-4', 'blocks', 'GRDN-1')]),
        ], 'Issues GRDN-1, GRDN-2, SHED-3: the blocks go round in a loop.'],
        'duplicates' => [fn (): array => [
            linearIssue('GRDN-1', status: 'Duplicate', relations: [linearRelation('GRDN-1', 'duplicate', 'GRDN-2')]),
            linearIssue('GRDN-2', status: 'Duplicate', relations: [linearRelation('GRDN-2', 'duplicate', 'GRDN-1')]),
        ], 'Issues GRDN-1, GRDN-2: the duplicates go round in a loop.'],
        'itself' => [fn (): array => [
            linearIssue('GRDN-1', relations: [linearRelation('GRDN-1', 'related', 'GRDN-1')]),
        ], "Issue GRDN-1: an issue can't be linked to itself."],
    ]);

    test('in a loop through a link made in Hub are refused', function () {
        importIssues([linearIssue('GRDN-1'), linearIssue('GRDN-2')]);
        app(LinkIssues::class)->handle($this->ada, hubIssue('GRDN-1'), IssueLinkType::Blocks, hubIssue('GRDN-2'));

        expect(refusedImport([linearIssue('GRDN-1'), linearIssue('GRDN-2', relations: [linearRelation('GRDN-2', 'blocks', 'GRDN-1')])]))
            ->toContain('Issues GRDN-1, GRDN-2: the blocks go round in a loop.');
    });
});

describe('duplicates', function () {
    test('with no original that Hub has become Canceled, with a note', function (array $relations) {
        expect(importIssues([linearIssue('GRDN-1', status: 'Duplicate', relations: $relations), linearIssue('GRDN-9', ['trashed' => true])]))
            ->toContain('Issue GRDN-1: a duplicate in Linear, but not of an issue that Hub has, so it became Canceled.')
            ->and(hubIssue('GRDN-1')->status)->toBe(IssueStatus::Canceled);
        expectTheImportToHold();
    })->with(['none' => [[]], 'in the trash' => [fn (): array => [linearRelation('GRDN-1', 'duplicate', 'GRDN-9')]]]);

    test('of several are of the one Hub made first, and related to the others', function () {
        $output = importIssues([
            linearIssue('GRDN-1', ['createdAt' => '2025-01-03T00:00:00Z'], 'Duplicate', relations: [linearRelation('GRDN-1', 'duplicate', 'GRDN-2'), linearRelation('GRDN-1', 'duplicate', 'GRDN-3')]),
            linearIssue('GRDN-2', ['createdAt' => '2025-01-02T00:00:00Z']),
            linearIssue('GRDN-3', ['createdAt' => '2025-01-01T00:00:00Z']),
        ]);

        expect(linksInHub())->toBe(['GRDN-1 duplicate_of GRDN-3', 'GRDN-2 related GRDN-1'])
            ->and($output)->toContain('Issue GRDN-1: a duplicate of several issues, so the links to all but one became Related.');
        expectTheImportToHold();
    });

    test('that are in another status are related instead', function () {
        expect(importIssues([linearIssue('GRDN-1', relations: [linearRelation('GRDN-1', 'duplicate', 'GRDN-2')]), linearIssue('GRDN-2')]))
            ->toContain("Issue GRDN-1: it isn't in Duplicate, so its link as a duplicate became Related.")
            ->and(linksInHub())->toBe(['GRDN-1 related GRDN-2'])
            ->and(hubIssue('GRDN-1')->status)->toBe(IssueStatus::Todo);
        expectTheImportToHold();
    });

    test('move in and out of Duplicate, and to a new original, as they do in Linear', function () {
        $to = fn (string $original): array => [linearRelation('GRDN-1', 'duplicate', $original)];
        $others = [linearIssue('GRDN-2'), linearIssue('GRDN-3')];
        importIssues([linearIssue('GRDN-1'), ...$others]);

        foreach ([
            [linearIssue('GRDN-1', status: 'Duplicate', relations: $to('GRDN-2')), ['GRDN-1 duplicate_of GRDN-2'], IssueStatus::Duplicate],
            [linearIssue('GRDN-1', status: 'Duplicate', relations: $to('GRDN-3')), ['GRDN-1 duplicate_of GRDN-3'], IssueStatus::Duplicate],
            [linearIssue('GRDN-1', status: 'Backlog', relations: $to('GRDN-3')), ['GRDN-1 related GRDN-3'], IssueStatus::Backlog],
            [linearIssue('GRDN-1', status: 'Duplicate', relations: $to('GRDN-3')), ['GRDN-1 duplicate_of GRDN-3'], IssueStatus::Duplicate],
            [linearIssue('GRDN-1', status: 'Duplicate'), [], IssueStatus::Canceled],
            [linearIssue('GRDN-1'), [], IssueStatus::Todo],
        ] as [$issue, $links, $status]) {
            importIssues([$issue, ...$others]);

            expect(linksInHub())->toBe($links)
                ->and(hubIssue('GRDN-1')->status)->toBe($status);
            expectTheImportToHold();
        }
    });

    test('marked in Hub only go back to Linear\'s status or original, and the link goes', function () {
        $issues = [linearIssue('GRDN-1'), linearIssue('GRDN-2'), linearIssue('GRDN-3')];
        importIssues($issues);
        app(LinkIssues::class)->handle($this->ada, hubIssue('GRDN-1'), IssueLinkType::DuplicateOf, madeInHub());

        expect(importFromLinear())->toContain('Links: 0 made, 1 removed, 0 unchanged.')
            ->and(linksInHub())->toBe([])
            ->and(hubIssue('GRDN-1')->status)->toBe(IssueStatus::Todo)
            ->and(importedHistory('GRDN-4'))->toBe([['link', null, 'Duplicated by GRDN-1'], ['link', 'Duplicated by GRDN-1', null]]);
        expectTheImportToHold();

        app(LinkIssues::class)->handle($this->ada, hubIssue('GRDN-1'), IssueLinkType::DuplicateOf, hubIssue('GRDN-2'));
        $issues[0] = linearIssue('GRDN-1', status: 'Duplicate', relations: [linearRelation('GRDN-1', 'duplicate', 'GRDN-3')]);
        importIssues($issues);
        expect(linksInHub())->toBe(['GRDN-1 duplicate_of GRDN-3']);
        expectTheImportToHold();
    });

    test('with an original only in Hub stay duplicates of it while Linear says Duplicate', function () {
        importIssues([linearIssue('GRDN-1', status: 'Duplicate'), linearIssue('GRDN-2')]);
        app(LinkIssues::class)->handle($this->ada, hubIssue('GRDN-1'), IssueLinkType::DuplicateOf, hubIssue('GRDN-2'));

        expect(importFromLinear())->not->toContain('Canceled')
            ->and(linksInHub())->toBe(['GRDN-1 duplicate_of GRDN-2'])
            ->and(hubIssue('GRDN-1')->status)->toBe(IssueStatus::Duplicate);
        expectTheImportToHold();
    });

    test('keep an original that has gone from Linear, until their status changes there', function () {
        importIssues([linearIssue('GRDN-1', status: 'Duplicate', relations: [linearRelation('GRDN-1', 'duplicate', 'GRDN-2')]), linearIssue('GRDN-2')]);

        importIssues([linearIssue('GRDN-1', status: 'Duplicate')]);
        expect(hubIssue('GRDN-1')->status)->toBe(IssueStatus::Duplicate)
            ->and(linksInHub())->toBe(['GRDN-1 duplicate_of GRDN-2']);
        expectTheImportToHold();

        importIssues([linearIssue('GRDN-1')]);
        expect(hubIssue('GRDN-1')->status)->toBe(IssueStatus::Todo)
            ->and(linksInHub())->toBe([]);
        expectTheImportToHold();
    });
});

test('a failure on the second page of issues saves nothing, and all reading comes before the first write', function () {
    $saved = [];
    fakeLinear(
        [linearTeam('GRDN', 'Garden')],
        instead: function (string $list, int $page) use (&$saved) {
            $saved[] = Project::query()->count();

            return $list === 'issues' && $page === 2 ? Http::response(['errors' => [['message' => 'Zanzibar']]]) : null;
        },
        issues: [linearIssue('GRDN-1'), linearIssue('GRDN-2'), linearIssue('GRDN-3')],
    );

    expect(importFromLinear(1))->toContain("Linear didn't give what Hub asked for (200).")
        ->not->toContain('Zanzibar')
        ->and($saved)->toBe([0, 0, 0, 0, 0])
        ->and(array_filter(rowsFromLinear()))->toBe([]);
});

test('a refused issue saves nothing of the rest, people and projects included', function () {
    refusedImport([
        linearIssue('GRDN-1', labels: ['label-Robin']),
        linearIssue('GRDN-2', ['state' => ['name' => 'Parked', 'type' => 'started']], parent: 'GRDN-1', relations: [linearRelation('GRDN-2', 'blocks', 'GRDN-1')]),
    ], [linearGroup('Reporter'), linearLabel('Robin', group: 'group-Reporter')]);

    expect(array_filter(rowsFromLinear()))->toBe([])
        ->and(User::query()->count())->toBe(1);
});

test('projects and then issues are locked before anything else in the transaction', function () {
    importIssues([linearIssue('GRDN-1')]);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    importFromLinear();

    expect(array_slice($queries, 0, 2))->toBe([
        'select "id" from "projects" order by "id" asc for update',
        'select "id" from "issues" order by "id" asc for update',
    ]);
});

test('a run over many unchanged issues makes no more queries than one over a few', function () {
    $issues = array_map(fn (int $number): array => linearIssue(
        "GRDN-{$number}",
        ['project' => ['id' => 'project-Pond liner']],
        labels: ['label-Leak'],
        relations: $number === 1 ? [] : [linearRelation("GRDN-{$number}", 'related', 'GRDN-1'), linearRelation("GRDN-{$number}", 'blocks', 'GRDN-1')],
        parent: $number === 1 ? null : 'GRDN-1',
    ), range(1, 20));
    $labels = [linearLabel('Leak')];
    $projects = [linearProject('Pond liner')];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    $queriesFor = function (array $issues) use ($labels, $projects, &$count): int {
        importIssues($issues, $labels, $projects);
        $count = 0;
        expect(importFromLinear())->toEndWith('Nothing changed: Hub already matches Linear.');

        return $count;
    };

    $few = $queriesFor(array_slice($issues, 0, 5));

    expect($queriesFor($issues))->toBe($few);
});

test('the guide\'s dry run works from start to end, in each of its databases', function (string $database, array $programs) {
    $this->ada->delete();
    fakeLinear(
        [linearTeam('GRDN', 'Garden')],
        [linearLabel('voice-memo')],
        projects: [linearProject('Pond liner')],
        issues: [
            linearIssue('GRDN-1', ['description' => 'Sent by Robin '.FOOTER_END]),
            linearIssue('GRDN-2', labels: ['label-voice-memo']),
            linearIssue('GRDN-9', ['trashed' => true]),
        ],
    );
    $dryRun = Str::before(Str::after((string) file_get_contents(base_path('docs/linear-import.md')), "\n## A dry run\n"), "\n## ");
    preg_match_all("/^ *DB_URL= DB_DATABASE={$database} php artisan (.+)$/m", $dryRun, $matches);
    $outputs = [];

    foreach ($matches[1] as $command) {
        $command = strtr($command, ['<KEY-1>' => 'GRDN-1', '<KEY>' => 'GRDN', '<name>' => 'Pond liner', '<your address>' => 'ada@example.com']);
        // Given as text, a command loses its backslashes.
        $code = preg_match("/\Atinker --execute '([^']+)'\z/", $command, $tinker) === 1
            ? Artisan::call('tinker', ['--execute' => $tinker[1]])
            : Artisan::call($command);
        $outputs[] = $output = Artisan::output();

        expect($code)->toBe(0, "{$command}\n{$output}");
    }

    $imports = array_keys($matches[1], 'linear:import', true);

    expect($imports)->toHaveCount(2)
        ->and($outputs[$imports[0]])->toContain('Made by: 1 by Caitlin, 1 by the capture processor, 0 by you.')
        ->and($outputs[$imports[1]])->toContain('Nothing changed: Hub already matches Linear.')
        ->and(Program::query()->orderBy('name')->pluck('name')->all())->toBe($programs);

    if ($database === 'hub_dry_run') {
        // The last command makes the next one, after the one in the trash.
        expect(hubIssue('GRDN-10')->reporter->email)->toBe('ada@example.com')
            ->and(implode($outputs))->toContain('"title": "Job GRDN-1"');
    }
})->with([
    'with Hub\'s own projects, labels and programs' => ['hub_dry_run', ['Caitlin', 'Capture processor', 'Factory']],
    'with nothing in it' => ['hub_dry_run_empty', ['Caitlin', 'Capture processor']],
]);

test('the guide\'s command removes an issue that is in the way', function () {
    importIssues([]);
    app(AddComment::class)->handle($this->ada, madeInHub(), 'Soon.');

    expect(preg_match("/tinker --execute '([^']*findByIdentifier[^']*delete[^']*)'/", (string) file_get_contents(base_path('docs/linear-import.md')), $matches))->toBe(1)
        ->and(Artisan::call('tinker', ['--execute' => str_replace('<KEY-1>', 'GRDN-1', $matches[1])]))->toBe(0)
        ->and(Comment::query()->count())->toBe(0);

    importIssues([linearIssue('GRDN-1')]);
    expect(Issue::query()->sole()->title)->toBe('Job GRDN-1');
    expectTheImportToHold();
});

test('an initiative of another of the project\'s teams is never used', function () {
    importIssues([linearIssue('SHED-1', ['project' => ['id' => 'project-Pond liner']])], projects: [linearProject('Pond liner')]);

    expect(hubIssue('SHED-1')->initiative_id)->toBeNull()
        ->and(Initiative::query()->count())->toBe(1);
    expectTheImportToHold();
});

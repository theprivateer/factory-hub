<?php

use App\Actions\Issues\CreateIssue;
use App\Actions\Issues\LinkIssues;
use App\Enums\IssueLinkType;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\IssueLink;
use App\Models\Label;
use App\Models\Program;
use App\Models\Project;
use App\Models\User;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    Process::fake([]);
    Process::preventStrayProcesses();

    $this->project = Project::factory()->create(['key' => 'HUB']);
    $this->person = User::factory()->create(['name' => 'Test Person', 'email' => 'person@example.com']);
    $this->program = Program::factory()->create(['name' => 'Factory']);
});

describe('issue:create', function () {
    test('makes an issue with a program as actor and a person as reporter, and prints its branch name', function () {
        $this->artisan('issue:create', ['project' => 'HUB', 'title' => 'Fix the widget', 'reporter' => 'person@example.com', '--program' => 'Factory'])
            ->expectsOutput('Created HUB-1: feature/hub-1-fix-the-widget')
            ->assertSuccessful();

        $issue = Issue::query()->sole();

        expect($issue->actor->is($this->program))->toBeTrue()
            ->and($issue->reporter->is($this->person))->toBeTrue();
    });

    test('without --program the reporter makes it, and the key and email are matched in any case', function () {
        $this->artisan('issue:create', ['project' => 'hub', 'title' => 'Fix the widget', 'reporter' => 'PERSON@example.com'])
            ->expectsOutput('Created HUB-1: feature/hub-1-fix-the-widget')
            ->assertSuccessful();

        expect(Issue::query()->sole()->actor->is($this->person))->toBeTrue();
    });

    test('saves a description and labels, matched by name in any case', function () {
        Label::factory()->create(['name' => 'Bug']);
        Label::factory()->create(['name' => 'Small job']);

        $this->artisan('issue:create', [
            'project' => 'HUB', 'title' => 'Fix the widget', 'reporter' => 'person@example.com',
            '--description' => 'It **sticks**.', '--label' => ['bug', 'SMALL JOB'],
        ])->assertSuccessful();

        $issue = Issue::query()->sole();
        expect($issue->description)->toBe('It **sticks**.')
            ->and($issue->labels()->orderBy('name')->pluck('name')->all())->toBe(['Bug', 'Small job']);
    });

    test('saves a status and priority, given in any case', function (string $status, string $priority) {
        $this->artisan('issue:create', [
            'project' => 'HUB', 'title' => 'Fix the widget', 'reporter' => 'person@example.com',
            '--status' => $status, '--priority' => $priority,
        ])->assertSuccessful();

        $issue = Issue::query()->sole();
        expect($issue->status)->toBe(IssueStatus::InProgress)
            ->and($issue->priority)->toBe(IssuePriority::Urgent);
    })->with([['in_progress', 'urgent'], ['IN_PROGRESS', 'Urgent']]);

    test('an issue made outside Triage has one status change, by the actor, and its times', function (string $option, IssueStatus $status, bool $isStarted, bool $isCompleted) {
        $this->artisan('issue:create', [
            'project' => 'HUB', 'title' => 'Fix the widget', 'reporter' => 'person@example.com',
            '--program' => 'Factory', '--status' => $option,
        ])->assertSuccessful();

        $issue = Issue::query()->sole();
        $change = $issue->statusChanges()->sole();

        expect($change->from_status)->toBeNull()
            ->and($change->to_status)->toBe($status)
            ->and($change->actor->is($this->program))->toBeTrue()
            ->and($issue->started_at !== null)->toBe($isStarted)
            ->and($issue->completed_at !== null)->toBe($isCompleted);
    })->with([
        'In Progress' => ['in_progress', IssueStatus::InProgress, true, false],
        'Done' => ['done', IssueStatus::Done, false, true],
    ]);

    test('--count passes the status and priority on to each process', function () {
        Process::fake(['*issue:create*' => Process::result('Created HUB-1: feature/hub-1-fix-the-widget')]);

        $this->artisan('issue:create', [
            'project' => 'HUB', 'title' => 'Fix the widget', 'reporter' => 'person@example.com',
            '--status' => 'todo', '--priority' => 'none', '--count' => '2',
        ])->assertSuccessful();

        Process::assertRanTimes(fn (PendingProcess $process): bool => is_array($process->command)
            && array_intersect(['--status=todo', '--priority=none'], $process->command) === ['--status=todo', '--priority=none'],
            times: 2);
    });

    test('--count passes the description and labels on to each process', function () {
        Label::factory()->create(['name' => 'Bug']);
        Label::factory()->create(['name' => 'Small job']);
        Process::fake(['*issue:create*' => Process::result('Created HUB-1: feature/hub-1-fix-the-widget')]);

        $this->artisan('issue:create', [
            'project' => 'HUB', 'title' => 'Fix the widget', 'reporter' => 'person@example.com',
            '--description' => 'It sticks.', '--label' => ['Bug', 'Small job'], '--count' => '2',
        ])->assertSuccessful();

        Process::assertRanTimes(fn (PendingProcess $process): bool => is_array($process->command)
            && array_intersect(['--description=It sticks.', '--label=Bug', '--label=Small job'], $process->command) === ['--description=It sticks.', '--label=Bug', '--label=Small job'],
            times: 2);
    });

    test('fails with the reason and makes nothing', function (array $arguments, string $message) {
        $this->artisan('issue:create', [
            'project' => 'HUB', 'title' => 'Fix the widget', 'reporter' => 'person@example.com', ...$arguments,
        ])
            ->expectsOutputToContain($message)
            ->assertFailed();

        expect(Issue::query()->count())->toBe(0)
            ->and($this->project->fresh()->last_issue_number)->toBe(0);
        Process::assertNothingRan();
    })->with([
        'an unknown project' => [['project' => 'XYZ'], "There's no project with the key XYZ."],
        'an unknown reporter' => [['reporter' => 'nobody@example.com'], "There's no person with the email address nobody@example.com."],
        'an unknown program' => [['--program' => 'Nobody'], "There's no program called Nobody. Create one with program:create first."],
        'an empty title' => [['title' => '   '], 'The title field is required.'],
        'an unknown status' => [['--status' => 'started'], "There's no status called started."],
        'an unknown status with --count' => [['--status' => 'started', '--count' => '3'], "There's no status called started."],
        'an unknown priority' => [['--priority' => '1'], "There's no priority called 1."],
        'an unknown priority with --count' => [['--priority' => 'top', '--count' => '3'], "There's no priority called top."],
        'the Duplicate status' => [['--status' => 'duplicate'], "Say which issue it's a duplicate of."],
        'an unknown label' => [['--label' => ['Nothing']], "There's no label called Nothing."],
        'an unknown label with --count' => [['--label' => ['Nothing'], '--count' => '3'], "There's no label called Nothing."],
        'a count of 0' => [['--count' => '0'], '--count must be from 1 to 50.'],
        'a count of 51' => [['--count' => '51'], '--count must be from 1 to 50.'],
        'a count that is not a number' => [['--count' => 'many'], '--count must be from 1 to 50.'],
        'an --at two minutes ahead' => [['--at' => (string) (time() + 120)], '--at must be a time within the next minute.'],
        'an --at that is not a time' => [['--at' => 'soon'], '--at must be a time within the next minute.'],
        'an unknown program with --count' => [['--program' => 'Nobody', '--count' => '3'], "There's no program called Nobody."],
    ]);

    test('an --at that has passed makes the issue straight away', function () {
        $started = microtime(true);

        $this->artisan('issue:create', ['project' => 'HUB', 'title' => 'Fix the widget', 'reporter' => 'person@example.com', '--at' => (string) (time() - 5)])
            ->expectsOutput('Created HUB-1: feature/hub-1-fix-the-widget')
            ->assertSuccessful();

        expect(microtime(true) - $started)->toBeLessThan(2.0);
    });

    test('--count runs one process for each issue, all told the same moment, and prints what each made', function () {
        Process::fake([
            '*issue:create*' => Process::sequence()
                ->push(Process::result('Created HUB-1: feature/hub-1-fix-the-widget'))
                ->push(Process::result('Created HUB-2: feature/hub-2-fix-the-widget'))
                ->push(Process::result('Created HUB-3: feature/hub-3-fix-the-widget')),
        ]);

        $this->artisan('issue:create', [
            'project' => 'HUB', 'title' => 'Fix the widget', 'reporter' => 'person@example.com', '--program' => 'Factory', '--count' => '3',
        ])
            ->expectsOutput('Created HUB-1: feature/hub-1-fix-the-widget')
            ->expectsOutput('Created HUB-2: feature/hub-2-fix-the-widget')
            ->expectsOutput('Created HUB-3: feature/hub-3-fix-the-widget')
            ->expectsOutput('Made 3 issues in HUB.')
            ->assertSuccessful();

        Process::assertRanTimes(function (PendingProcess $process): bool {
            $command = $process->command;

            return is_array($command)
                && array_slice($command, 1, 6) === [base_path('artisan'), 'issue:create', 'HUB', 'Fix the widget', 'person@example.com', '--program=Factory']
                && str_starts_with($command[7], '--at=')
                && collect($command)->doesntContain(fn (string $part): bool => str_starts_with($part, '--count'))
                && $process->path === base_path();
        }, times: 3);

        $ats = [];
        Process::assertRan(function (PendingProcess $process) use (&$ats): bool {
            $ats[] = $process->command[7];

            return true;
        });

        expect(array_unique($ats))->toHaveCount(1)
            ->and((float) substr($ats[0], 5))->toBeGreaterThan(microtime(true) - 5)
            ->and(Issue::query()->count())->toBe(0);
    });

    test('--count fails when a process does, and prints its error', function () {
        Process::fake([
            '*issue:create*' => Process::sequence()
                ->push(Process::result('Created HUB-1: feature/hub-1-fix-the-widget'))
                ->push(Process::result(output: '', errorOutput: 'Something went wrong in the child.', exitCode: 1)),
        ]);

        $this->artisan('issue:create', [
            'project' => 'HUB', 'title' => 'Fix the widget', 'reporter' => 'person@example.com', '--count' => '2',
        ])
            ->expectsOutputToContain('Something went wrong in the child.')
            ->doesntExpectOutputToContain('Made 2 issues')
            ->assertFailed();
    });
});

describe('issue:list', function () {
    test('lists the issues in number order, with the count and the last number', function () {
        app(CreateIssue::class)->handle($this->person, $this->project, $this->person, 'First issue');
        app(CreateIssue::class)->handle($this->program, $this->project, $this->person, 'Second issue');

        $this->artisan('issue:list', ['project' => 'hub'])
            ->expectsTable(['Issue', 'Status', 'Priority', 'Reporter', 'Title'], [
                ['HUB-1', 'Triage', 'No priority', 'Test Person', 'First issue'],
                ['HUB-2', 'Triage', 'No priority', 'Test Person', 'Second issue'],
            ])
            ->expectsOutput('HUB has 2 issues, and its last issue number is 2.')
            ->assertSuccessful();
    });

    test('says when a project has no issues yet', function () {
        $this->artisan('issue:list', ['project' => 'HUB'])
            ->expectsOutput('HUB has no issues yet.')
            ->assertSuccessful();
    });

    test('fails for an unknown project', function () {
        $this->artisan('issue:list', ['project' => 'XYZ'])
            ->expectsOutputToContain("There's no project with the key XYZ.")
            ->assertFailed();
    });
});

describe('issue:link', function () {
    beforeEach(function () {
        app(CreateIssue::class)->handle($this->person, $this->project, $this->person, 'First issue');
        app(CreateIssue::class)->handle($this->person, $this->project, $this->person, 'Second issue');
    });

    test('adds and removes a link, saying when there was nothing to do', function () {
        $arguments = ['issue' => 'hub-1', 'type' => 'blocks', 'other' => 'HUB-2', '--person' => 'PERSON@example.com'];

        $this->artisan('issue:link', $arguments)
            ->expectsOutput('Linked HUB-1 to HUB-2: Blocks.')
            ->assertSuccessful();
        $this->artisan('issue:link', $arguments)
            ->expectsOutput('HUB-1 and HUB-2 already have that link: Blocks.')
            ->assertSuccessful();

        expect(IssueLink::query()->sole()->actor->is($this->person))->toBeTrue();

        $this->artisan('issue:link', [...$arguments, '--remove' => true])
            ->expectsOutput('Removed the link from HUB-1 to HUB-2: Blocks.')
            ->assertSuccessful();
        $this->artisan('issue:link', [...$arguments, '--remove' => true])
            ->expectsOutput("HUB-1 and HUB-2 don't have that link: Blocks.")
            ->assertSuccessful();

        expect(IssueLink::query()->count())->toBe(0);
    });

    test('a program can make a link', function () {
        $this->artisan('issue:link', ['issue' => 'HUB-1', 'type' => 'related', 'other' => 'HUB-2', '--program' => 'Factory'])
            ->expectsOutput('Linked HUB-1 to HUB-2: Related.')
            ->assertSuccessful();

        expect(IssueLink::query()->sole()->actor->is($this->program))->toBeTrue();
    });

    test('fails with the reason and stores nothing', function (array $arguments, string $message) {
        $this->artisan('issue:link', [
            'issue' => 'HUB-1', 'type' => 'blocks', 'other' => 'HUB-2', ...$arguments,
        ])
            ->expectsOutputToContain($message)
            ->assertFailed();

        expect(IssueLink::query()->count())->toBe(0);
    })->with([
        'an unknown issue' => [['issue' => 'HUB-99', '--person' => 'person@example.com'], "There's no issue HUB-99."],
        'an unknown other issue' => [['other' => 'nonsense', '--person' => 'person@example.com'], "There's no issue nonsense."],
        'an unknown type' => [['type' => 'follows', '--person' => 'person@example.com'], "There's no link type called follows."],
        'an unknown person' => [['--person' => 'nobody@example.com'], "There's no person with the email address nobody@example.com."],
        'an unknown program' => [['--program' => 'Nobody'], "There's no program called Nobody."],
        'neither a person nor a program' => [[], 'Give exactly one of --person or --program.'],
        'both a person and a program' => [['--person' => 'person@example.com', '--program' => 'Factory'], 'Give exactly one of --person or --program.'],
        'a link to itself' => [['other' => 'HUB-1', '--person' => 'person@example.com'], "An issue can't be linked to itself."],
    ]);

    test('fails when the link would make a loop', function () {
        $this->artisan('issue:link', ['issue' => 'HUB-1', 'type' => 'blocks', 'other' => 'HUB-2', '--program' => 'Factory'])
            ->assertSuccessful();

        $this->artisan('issue:link', ['issue' => 'HUB-2', 'type' => 'blocks', 'other' => 'HUB-1', '--program' => 'Factory'])
            ->expectsOutputToContain("HUB-1 already blocks HUB-2, directly or through other issues, so HUB-2 can't block it.")
            ->assertFailed();

        expect(IssueLink::query()->count())->toBe(1);
    });
});

describe('issue:links', function () {
    beforeEach(function () {
        app(CreateIssue::class)->handle($this->person, $this->project, $this->person, 'First issue');
        app(CreateIssue::class)->handle($this->person, $this->project, $this->person, 'Second issue');
        app(CreateIssue::class)->handle($this->person, $this->project, $this->person, 'Third issue');
    });

    test("shows the status and links from each end, in the types' order", function () {
        [$first, $second, $third] = Issue::query()->orderBy('number')->get()->all();

        app(LinkIssues::class)->handle($this->person, $first, IssueLinkType::DuplicateOf, $second);
        app(LinkIssues::class)->handle($this->person, $first, IssueLinkType::Related, $third);

        $this->artisan('issue:links', ['issue' => 'hub-1'])
            ->expectsOutput('HUB-1 is in Duplicate.')
            ->expectsTable(['Link', 'Issue', 'Status', 'Title'], [
                ['Related', 'HUB-3', 'Triage', 'Third issue'],
                ['Duplicate of', 'HUB-2', 'Triage', 'Second issue'],
            ])
            ->assertSuccessful();

        $this->artisan('issue:links', ['issue' => 'HUB-2'])
            ->expectsOutput('HUB-2 is in Triage.')
            ->expectsTable(['Link', 'Issue', 'Status', 'Title'], [
                ['Duplicated by', 'HUB-1', 'Duplicate', 'First issue'],
            ])
            ->assertSuccessful();
    });

    test('says when there are none', function () {
        $this->artisan('issue:links', ['issue' => 'HUB-1'])
            ->expectsOutput('HUB-1 is in Triage.')
            ->expectsOutput('HUB-1 has no links.')
            ->assertSuccessful();
    });

    test('fails for an unknown issue', function () {
        $this->artisan('issue:links', ['issue' => 'HUB-99'])
            ->expectsOutputToContain("There's no issue HUB-99.")
            ->assertFailed();
    });
});

describe('linear:check-branch-names', function () {
    beforeEach(function () {
        $this->path = tempnam(sys_get_temp_dir(), 'branch-names');
    });

    afterEach(function () {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    });

    $entries = [
        ['id' => 'ABC-7', 'title' => 'Mend the garden gate', 'gitBranchName' => 'feature/abc-7-mend-the-garden-gate'],
        ['id' => 'ABC-8', 'title' => 'Paint the shed (twice)', 'gitBranchName' => 'feature/abc-8-paint-the-shed-twice'],
        ['id' => 'ABC-9', 'title' => 'Sweep the yard', 'gitBranchName' => 'feature/abc-9-sweep-the-patio'],
        ['id' => 'ABC-10', 'title' => 'Water the plants'],
        ['id' => 'not an identifier', 'title' => 'Feed the fish', 'gitBranchName' => 'feature/abc-11-feed-the-fish'],
    ];

    test('prints only the counts, and fails when any differ', function (array $options) use ($entries) {
        file_put_contents($this->path, json_encode(['issues' => $entries]));

        $command = $this->artisan('linear:check-branch-names', ['path' => $this->path, ...$options])
            ->expectsOutput('Matched: 2. Differed: 1. Skipped: 2.');

        foreach ($entries as $entry) {
            foreach ($entry as $value) {
                $command->doesntExpectOutputToContain($value);
            }
        }

        $command->assertFailed();
    })->with([
        'quietly' => [[]],
        'verbosely' => [['-v' => true]],
    ]);

    test('succeeds when all match, and takes a list as well as an object with issues', function () use ($entries) {
        file_put_contents($this->path, json_encode(array_slice($entries, 0, 2)));

        $this->artisan('linear:check-branch-names', ['path' => $this->path])
            ->expectsOutput('Matched: 2. Differed: 0. Skipped: 0.')
            ->assertSuccessful();
    });

    test('fails with a fixed message that never quotes the file', function (string $content, string $message) {
        file_put_contents($this->path, $content);

        $this->artisan('linear:check-branch-names', ['path' => $this->path])
            ->expectsOutputToContain($message)
            ->doesntExpectOutputToContain('Mend the garden gate')
            ->assertFailed();
    })->with([
        'not JSON' => ['{"title": "Mend the garden gate"', "isn't JSON."],
        'no list of issues' => ['{"title": "Mend the garden gate"}', 'has no list of issues.'],
    ]);

    test('fails when it compared nothing', function (string $content, string $counts) {
        file_put_contents($this->path, $content);

        $this->artisan('linear:check-branch-names', ['path' => $this->path])
            ->expectsOutput($counts)
            ->expectsOutputToContain('has no issues to compare.')
            ->doesntExpectOutputToContain('Water the plants')
            ->assertFailed();
    })->with([
        'an empty object' => ['{}', 'Matched: 0. Differed: 0. Skipped: 0.'],
        'an empty list' => ['[]', 'Matched: 0. Differed: 0. Skipped: 0.'],
        'an empty list of issues' => ['{"issues": []}', 'Matched: 0. Differed: 0. Skipped: 0.'],
        'every entry skipped' => [
            json_encode(['issues' => [
                ['id' => '0b6f3c9e-uuid', 'title' => 'Water the plants', 'gitBranchName' => 'feature/abc-10-water-the-plants'],
                ['id' => 'ABC-10', 'title' => 'Water the plants'],
            ]]),
            'Matched: 0. Differed: 0. Skipped: 2.',
        ],
    ]);

    test('fails when there is no file', function () {
        unlink($this->path);

        $this->artisan('linear:check-branch-names', ['path' => $this->path])
            ->expectsOutputToContain("There's no file at")
            ->assertFailed();
    });
});

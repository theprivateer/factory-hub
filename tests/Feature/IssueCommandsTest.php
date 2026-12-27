<?php

use App\Actions\Issues\CreateIssue;
use App\Models\Issue;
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

<?php

use App\Actions\Issues\ChangeIssueStatus;
use App\Enums\IssueStatus;
use App\Enums\PullRequestState;
use App\Jobs\HandlePullRequestDelivery;
use App\Models\GitHubDelivery;
use App\Models\Issue;
use App\Models\Program;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->travelTo('2026-01-15 10:00:00');
    useGitHubWebhook();
    $this->person = User::factory()->create(['name' => 'Ada Member']);
    $this->project = Project::factory()->create(['key' => 'HUB']);
    [$this->first, $this->second] = Issue::factory()->inProject($this->project)->withStatus(IssueStatus::InReview)->count(2)->create()->all();
});

/**
 * Send a delivery of a pull request, and leave it waiting for the worker.
 *
 * @param  string  $event  an action, or `merged`, which is `closed` with `merged` true
 * @param  int  $minute  past nine, when the pull request was last changed
 * @param  array<string, mixed>  $changes
 */
function wait(string $event, string $body, int $minute, int $number = 7, array $changes = [], ?string $id = null): void
{
    deliver(pullRequestPayload([
        'action' => $event === 'merged' ? 'closed' : $event,
        'pull_request.number' => $number,
        'pull_request.title' => 'Stop the kettle leaking',
        'pull_request.body' => $body,
        'pull_request.head.ref' => 'mend-kettle',
        'pull_request.state' => in_array($event, ['merged', 'closed'], true) ? 'closed' : 'open',
        'pull_request.merged' => $event === 'merged',
        'pull_request.updated_at' => sprintf('2026-01-15T09:%02d:00Z', $minute),
        ...$changes,
    ]), $id)->assertStatus(202);
}

/** What an edit says after the merge. */
const MERGED_ALREADY = ['pull_request.state' => 'closed', 'pull_request.merged' => true];

/**
 * Let the worker handle what's waiting, in the order it came.
 */
function work(): void
{
    runQueueWorker();

    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0);
}

/**
 * Send a delivery and handle it.
 *
 * @param  array<string, mixed>  $changes
 */
function hear(string $event, string $body, int $minute, int $number = 7, array $changes = []): void
{
    wait($event, $body, $minute, $number, $changes);
    work();
}

/**
 * @return array<int, bool> whether each of the issue's pull requests fixes it, by number
 */
function fixesOf(Issue $issue): array
{
    return $issue->pullRequests()->get()
        ->mapWithKeys(fn (PullRequest $pullRequest): array => [$pullRequest->number => $pullRequest->fixesIssue()])->all();
}

/**
 * Do something once, straight after the first query whose SQL holds this text.
 */
function onceAfter(string $text, Closure $do): void
{
    $done = false;
    DB::listen(function (QueryExecuted $query) use ($text, $do, &$done): void {
        if (! $done && str_contains($query->sql, $text)) {
            $done = true;
            $do();
        }
    });
}

test('a merged pull request closes the issue it fixes, as GitHub', function () {
    $factory = Program::factory()->create(['name' => 'Factory']);
    app(ChangeIssueStatus::class)->handle($factory, $this->first, IssueStatus::InProgress);

    hear('opened', 'Fixes HUB-1', 10);
    expect($this->first->refresh()->status)->toBe(IssueStatus::InProgress);

    hear('merged', 'Fixes HUB-1', 20);

    $change = $this->first->statusChanges()->get()->last();
    expect($this->first->refresh()->status)->toBe(IssueStatus::Done)
        ->and($this->first->completed_at?->toDateTimeString())->toBe('2026-01-15 10:00:00')
        ->and($change->from_status)->toBe(IssueStatus::InProgress)
        ->and($change->to_status)->toBe(IssueStatus::Done)
        ->and($change->actor)->toBeInstanceOf(Program::class)
        ->and($change->actor->actorName())->toBe('GitHub')
        ->and($this->first->lastMovedToInProgressBy()?->is($factory))->toBeTrue()
        ->and($this->second->refresh()->status)->toBe(IssueStatus::InReview);
});

test('with two that fix it, the first merge leaves the issue and the second closes it', function () {
    hear('opened', 'Fixes HUB-1', 10);
    hear('opened', 'Closes HUB-1', 11, number: 8);

    hear('merged', 'Fixes HUB-1', 20);
    expect($this->first->refresh()->status)->toBe(IssueStatus::InReview)
        ->and(Program::query()->count())->toBe(0);

    hear('merged', 'Closes HUB-1', 21, number: 8);
    expect($this->first->refresh()->status)->toBe(IssueStatus::Done)
        ->and($this->first->statusChanges()->count())->toBe(1);
});

test('one closed without merging changes nothing', function () {
    hear('opened', 'Fixes HUB-1', 10);
    hear('closed', 'Fixes HUB-1', 20);

    expect($this->first->refresh()->status)->toBe(IssueStatus::InReview);
});

test('one that only mentions the issue does not close it', function () {
    hear('opened', 'For HUB-1', 10, changes: ['pull_request.head.ref' => 'feature/hub-1-the-kettle']);
    hear('merged', 'For HUB-1', 20, changes: ['pull_request.head.ref' => 'feature/hub-1-the-kettle']);

    expect($this->first->refresh()->status)->toBe(IssueStatus::InReview)
        ->and(fixesOf($this->first))->toBe([7 => false]);
});

test('another pull request holds the issue open only while it is open or a draft, and fixes it', function (array $events, string $body, bool $closes, array $changes = []) {
    foreach ($events as $minute => $event) {
        hear($event, $body, $minute, number: 8, changes: $changes);
    }

    hear('opened', 'Fixes HUB-1', 10);
    hear('merged', 'Fixes HUB-1', 20);

    expect($this->first->refresh()->status)->toBe($closes ? IssueStatus::Done : IssueStatus::InReview);
})->with([
    'open' => [['opened'], 'Fixes HUB-1', false],
    'a draft' => [['opened'], 'Fixes HUB-1', false, ['pull_request.draft' => true]],
    'closed' => [['opened', 'closed'], 'Fixes HUB-1', true],
    'reopened' => [['opened', 'closed', 'reopened'], 'Fixes HUB-1', false],
    'open, and only mentions it' => [['opened'], 'After HUB-1', true],
    'open, and fixes another' => [['opened'], 'Fixes HUB-2, after HUB-1', true],
]);

test('closing or editing the last one that held the issue open does not close it', function (string $event, string $body) {
    hear('opened', 'Fixes HUB-1', 10);
    hear('opened', 'Fixes HUB-1', 10, number: 8);
    hear('merged', 'Fixes HUB-1', 20);

    hear($event, $body, 30, number: 8);

    expect($this->first->refresh()->status)->toBe(IssueStatus::InReview);
})->with(['closed' => ['closed', 'Fixes HUB-1'], 'edited' => ['edited', 'After HUB-1']]);

test('every open status moves to Done', function (IssueStatus $status) {
    $this->first->forceFill(['status' => $status])->save();

    hear('merged', 'Fixes HUB-1', 20);

    expect($this->first->refresh()->status)->toBe(IssueStatus::Done);
})->with(array_filter(IssueStatus::cases(), fn (IssueStatus $status): bool => ! $status->isClosed()));

test('an issue that is closed already is left as it was', function (IssueStatus $status) {
    $this->first->forceFill(['status' => $status, 'completed_at' => $status === IssueStatus::Done ? now()->subDay() : null])->save();
    $before = $this->first->refresh()->getAttributes();
    $this->travel(1)->hours();

    hear('merged', 'Fixes HUB-1', 20);

    expect($this->first->refresh()->getAttributes())->toBe($before)
        ->and($this->first->statusChanges()->count())->toBe(0)
        ->and(Program::query()->count())->toBe(0);
})->with(array_filter(IssueStatus::cases(), fn (IssueStatus $status): bool => $status->isClosed()));

test('one that fixes two issues closes the one that nothing else holds open', function () {
    hear('opened', 'Fixes HUB-2', 10, number: 8);
    hear('merged', 'Fixes HUB-1, fixes HUB-2', 20);

    expect($this->first->refresh()->status)->toBe(IssueStatus::Done)
        ->and($this->second->refresh()->status)->toBe(IssueStatus::InReview);

    hear('merged', 'Fixes HUB-2', 30, number: 8);

    expect($this->second->refresh()->status)->toBe(IssueStatus::Done);
});

test('the parent and the sub-issues are left alone', function () {
    $parent = Issue::factory()->inProject($this->project)->create();
    $this->first->forceFill(['parent_id' => $parent->id])->save();
    $this->second->forceFill(['parent_id' => $this->first->id])->save();

    hear('merged', 'Fixes HUB-1', 20);

    expect($this->first->refresh()->status)->toBe(IssueStatus::Done)
        ->and($parent->refresh()->status)->toBe(IssueStatus::Triage)
        ->and($this->second->refresh()->status)->toBe(IssueStatus::InReview);
});

describe('which text counts', function () {
    test('an edit before the merge adds or removes Fixes', function () {
        hear('opened', 'Fixes HUB-1, after HUB-2', 10);
        expect([fixesOf($this->first), fixesOf($this->second)])->toBe([[7 => true], [7 => false]]);

        hear('edited', 'Fixes HUB-2', 15);
        expect([fixesOf($this->first), fixesOf($this->second)])->toBe([[7 => false], [7 => true]]);

        hear('merged', 'Fixes HUB-2', 20);
        expect($this->first->refresh()->status)->toBe(IssueStatus::InReview)
            ->and($this->second->refresh()->status)->toBe(IssueStatus::Done);
    });

    test('of two from the same second, the last to arrive decides', function () {
        wait('opened', 'Fixes HUB-1', 10);
        wait('edited', 'Fixes HUB-2', 10);
        work();

        expect([fixesOf($this->first), fixesOf($this->second)])->toBe([[7 => false], [7 => true]]);
    });

    test('an older delivery handled late changes no flag, even once the newer one has been cleared', function (bool $cleared) {
        hear('edited', 'After HUB-1', 15);
        if ($cleared) {
            GitHubDelivery::query()->delete();
        }

        hear('opened', 'Fixes HUB-1, fixes HUB-2', 10);

        expect([fixesOf($this->first), fixesOf($this->second)])->toBe([[7 => false], [7 => false]]);
    })->with([false, true]);

    test('an edit after the merge changes no flag, and a link it adds has none', function (bool $cleared) {
        hear('merged', 'Fixes HUB-1', 20);
        if ($cleared) {
            GitHubDelivery::query()->delete();
        }

        hear('edited', 'After HUB-1, fixes HUB-2', 30, changes: MERGED_ALREADY);

        expect([fixesOf($this->first), fixesOf($this->second)])->toBe([[7 => true], [7 => false]])
            ->and($this->second->refresh()->status)->toBe(IssueStatus::InReview);
    })->with(['the merge is still stored' => false, 'the merge has been cleared' => true]);
});

describe('the order deliveries are handled in', function () {
    test('the merge and a later edit give the same result either way round', function (bool $mergeFirst, bool $hasRow, ?bool $merged) {
        if ($hasRow) {
            hear('opened', 'After HUB-1', 10);
        }

        $steps = [
            fn () => wait('merged', 'Fixes HUB-1', 20),
            fn () => wait('edited', 'Fixes HUB-2', 30, changes: [...MERGED_ALREADY, 'pull_request.merged' => $merged]),
        ];
        foreach ($mergeFirst ? $steps : array_reverse($steps) as $step) {
            $step();
        }
        work();

        expect($this->first->refresh()->status)->toBe(IssueStatus::Done)
            ->and($this->first->statusChanges()->count())->toBe(1)
            ->and($this->second->refresh()->status)->toBe(IssueStatus::InReview)
            ->and([fixesOf($this->first), fixesOf($this->second)])->toBe([[7 => true], [7 => false]])
            ->and(PullRequest::query()->sole()->state)->toBe(PullRequestState::Merged);
    })->with([true, false])->with(['with a row' => true, 'with none' => false])->with(['says merged' => true, 'says null' => null]);

    test('a later edit that does not say it merged, handled before the merge arrives, does not stop the merge closing the issue', function () {
        hear('opened', 'After HUB-1', 10);
        hear('edited', 'Fixes HUB-2', 30, changes: ['pull_request.state' => 'closed', 'pull_request.merged' => null]);
        expect(PullRequest::query()->sole()->state)->toBe(PullRequestState::Closed)
            ->and(fixesOf($this->second))->toBe([7 => true]);

        hear('merged', 'Fixes HUB-1', 20);

        expect($this->first->refresh()->status)->toBe(IssueStatus::Done)
            ->and($this->second->refresh()->status)->toBe(IssueStatus::InReview)
            ->and([fixesOf($this->first), fixesOf($this->second)])->toBe([[7 => true], [7 => false]])
            ->and(PullRequest::query()->sole()->state)->toBe(PullRequestState::Merged);
    });

    test('an older job that sees the merge first closes what the merge says, before the link exists', function (string $older) {
        wait('opened', $older, 10);
        wait('merged', 'Fixes HUB-1', 20);

        // Only the older one's job runs.
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--memory' => 4096])->assertSuccessful();

        expect(GitHubDelivery::query()->whereNull('handled_at')->sole()->merged)->toBeTrue()
            ->and($this->first->refresh()->status)->toBe(IssueStatus::Done)
            ->and($this->second->refresh()->status)->toBe(IssueStatus::InReview);

        work();
        expect($this->first->statusChanges()->count())->toBe(1);
    })->with(['names nothing' => 'No issue.', 'fixes another' => 'Fixes HUB-2']);

    test('the merge closes the issue once the earlier deliveries have been cleared', function () {
        hear('opened', 'Fixes HUB-1', 10);
        GitHubDelivery::query()->delete();

        hear('merged', 'Fixes HUB-1', 20);

        expect($this->first->refresh()->status)->toBe(IssueStatus::Done);
    });

    test('one closed, reopened and then merged closes the issue', function () {
        foreach (['opened', 'closed', 'reopened'] as $minute => $event) {
            hear($event, 'Fixes HUB-1', $minute);
        }
        expect($this->first->refresh()->status)->toBe(IssueStatus::InReview);

        hear('merged', 'Fixes HUB-1', 20);

        expect($this->first->refresh()->status)->toBe(IssueStatus::Done);
    });
});

describe('only a merge that is new to Hub', function () {
    test('an issue reopened after it closed is closed again only by another pull request', function () {
        $id = (string) Str::uuid();
        wait('merged', 'Fixes HUB-1', 20, id: $id);
        work();
        app(ChangeIssueStatus::class)->handle($this->person, $this->first, IssueStatus::Todo);

        // The same delivery again, and then a job left over for it.
        deliver(pullRequestPayload(), $id)->assertOk()->assertExactJson(['message' => 'Already handled.']);
        HandlePullRequestDelivery::dispatch(GitHubDelivery::query()->sole()->id);
        work();
        expect($this->first->refresh()->status)->toBe(IssueStatus::Todo);

        hear('edited', 'Fixes HUB-1 for good', 30, changes: MERGED_ALREADY);
        expect($this->first->refresh()->status)->toBe(IssueStatus::Todo);

        // As if it was sent again after Hub had cleared it.
        GitHubDelivery::query()->delete();
        hear('merged', 'Fixes HUB-1', 20);
        expect($this->first->refresh()->status)->toBe(IssueStatus::Todo);

        hear('merged', 'Fixes HUB-1', 40, number: 8);
        expect($this->first->refresh()->status)->toBe(IssueStatus::Done);
    });

    test('an old merge that had no row links when an edit names an issue, and closes nothing', function (bool $cleared) {
        hear('merged', 'No issue.', 20);
        expect(PullRequest::query()->count())->toBe(0);
        if ($cleared) {
            GitHubDelivery::query()->delete();
        }

        hear('edited', 'Fixes HUB-1', 30, changes: MERGED_ALREADY);

        expect($this->first->refresh()->status)->toBe(IssueStatus::InReview)
            ->and(fixesOf($this->first))->toHaveKey(7)
            ->and(PullRequest::query()->sole()->state)->toBe(PullRequestState::Merged);
    })->with(['the merge is still stored' => false, 'the merge has been cleared' => true]);

    test('a merge handled before the issue existed links to it later, and does not close it', function () {
        hear('merged', 'Fixes HUB-3', 20);
        $third = Issue::factory()->inProject($this->project)->create();

        hear('edited', 'Fixes HUB-3', 30, changes: MERGED_ALREADY);

        expect(fixesOf($third))->toBe([7 => true])
            ->and($third->refresh()->status)->toBe(IssueStatus::Triage);
    });

    test('a merge that Hub missed closes the issue when an edit says it', function () {
        hear('opened', 'Fixes HUB-1', 10);
        hear('edited', 'Fixes HUB-1', 30, changes: MERGED_ALREADY);

        expect($this->first->refresh()->status)->toBe(IssueStatus::Done);
    });
});

describe("GitHub's program", function () {
    test('it is made once, and one with that name already is used, in any case', function (?string $name) {
        $existing = $name === null ? null : Program::factory()->create(['name' => $name]);

        hear('merged', 'Fixes HUB-1', 20);
        hear('merged', 'Fixes HUB-2', 20, number: 8);

        $program = Program::query()->sole();
        expect($program->name)->toBe($name ?? 'GitHub')
            ->and($existing === null || $program->is($existing))->toBeTrue()
            ->and($this->first->statusChanges()->sole()->actor->is($program))->toBeTrue()
            ->and($this->second->statusChanges()->sole()->actor->is($program))->toBeTrue();
    })->with(['none yet' => null, 'the same name' => 'GitHub', 'another case' => 'github']);

    // The tests share one connection, so two workers can't race. This is the second one's insert failing.
    test('another worker making it at the same moment does no harm', function () {
        onceAfter('lower(name) = ?', fn () => DB::table('programs')->insert(['name' => 'GitHub']));

        hear('merged', 'Fixes HUB-1', 20);

        expect($this->first->refresh()->status)->toBe(IssueStatus::Done)
            ->and($this->first->statusChanges()->sole()->actor->is(Program::query()->sole()))->toBeTrue();
    });
});

test('a failure while closing undoes everything, and the next try closes the issue', function (bool $hasRow) {
    if ($hasRow) {
        hear('opened', 'After HUB-1', 10);
    }
    onceAfter('insert into "issue_status_changes"', fn () => throw new RuntimeException('The change failed.'));

    wait('merged', 'Fixes HUB-1', 20);
    runQueueWorker();

    expect($this->first->refresh()->status)->toBe(IssueStatus::InReview)
        ->and($this->first->statusChanges()->count())->toBe(0)
        ->and(fixesOf($this->first))->toBe($hasRow ? [7 => false] : [])
        ->and(PullRequest::query()->value('state'))->toBe($hasRow ? PullRequestState::Open : null)
        ->and(Program::query()->count())->toBe(0)
        ->and(GitHubDelivery::query()->whereNull('handled_at')->count())->toBe(1);

    $this->travel(10)->seconds();
    work();

    expect($this->first->refresh()->status)->toBe(IssueStatus::Done)
        ->and($this->first->statusChanges()->count())->toBe(1);
})->with(['with a row before' => true, 'with none' => false]);

// Real races can't be tested, as the tests share one connection, so these go by the queries.
describe('locks', function () {
    test('issues are locked in id order before any link is added, and what holds them open is read after', function () {
        $steps = [];
        DB::listen(function (QueryExecuted $query) use (&$steps): void {
            $step = match (true) {
                preg_match('/from "issues" where "issues"\."id" in \((.+)\) order by "id" asc for update\z/', $query->sql, $ids) === 1 => "lock {$ids[1]}",
                str_starts_with($query->sql, 'insert into "issue_pull_request"') => 'link',
                str_starts_with($query->sql, 'select distinct') => 'held open',
                str_starts_with($query->sql, 'insert into "programs"') => 'program',
                default => null,
            };
            if ($step !== null) {
                $steps[] = $step;
            }
        });
        [$first, $second] = [$this->first->id, $this->second->id];

        hear('merged', 'Fixes HUB-2, after HUB-1', 20);

        expect($steps)->toBe(["lock {$first}, {$second}", 'link', "lock {$second}", 'held open', 'program', "lock {$second}"]);
    });

    test('a pull request that merges while this one waits for the issue no longer holds it open', function () {
        hear('opened', 'Fixes HUB-1', 10, number: 8);
        $locks = 0;
        DB::listen(function (QueryExecuted $query) use (&$locks): void {
            if (str_contains($query->sql, 'from "issues"') && str_ends_with($query->sql, 'for update') && ++$locks === 2) {
                DB::table('pull_requests')->where('number', 8)->update(['state' => 'merged']);
            }
        });

        hear('merged', 'Fixes HUB-1', 20);

        expect($this->first->refresh()->status)->toBe(IssueStatus::Done);
    });

    test('a status changed on a screen at the same moment is read again, and stands', function () {
        // After the look-up that first reads the issue, and before it's locked.
        onceAfter('select "id", "project_id", "number", "title", "status" from "issues"', function (): void {
            app(ChangeIssueStatus::class)->handle($this->person, $this->first, IssueStatus::Canceled);
        });

        hear('merged', 'Fixes HUB-1', 20);

        expect($this->first->refresh()->status)->toBe(IssueStatus::Canceled)
            ->and($this->first->statusChanges()->sole()->actor->is($this->person))->toBeTrue();
    });

    test('with no merge, no issue is locked', function () {
        $locks = 0;
        DB::listen(function (QueryExecuted $query) use (&$locks): void {
            $locks += (int) (str_contains($query->sql, 'from "issues"') && str_ends_with($query->sql, 'for update'));
        });

        hear('opened', 'Fixes HUB-1', 10);
        hear('closed', 'Fixes HUB-1', 20);

        expect($locks)->toBe(0);
    });
});

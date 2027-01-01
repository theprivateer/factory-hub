<?php

use App\Enums\PullRequestState;
use App\Models\GitHubDelivery;
use App\Models\Issue;
use App\Models\Project;
use App\Models\PullRequest;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->travelTo('2026-01-15 10:00:00');
    useGitHubWebhook();
    $this->project = Project::factory()->create(['key' => 'HUB']);
    [$this->first, $this->second] = Issue::factory()->inProject($this->project)->count(2)->create()->all();
});

/**
 * Send a delivery of pull request 7, which names no issue unless a change says so.
 *
 * @param  array<string, mixed>  $changes
 */
function receive(array $changes = []): void
{
    deliver(pullRequestPayload([
        'pull_request.title' => 'Stop the kettle leaking',
        'pull_request.body' => null,
        'pull_request.head.ref' => 'fix-kettle',
        ...$changes,
    ]))->assertStatus(202);
}

/**
 * Send one and let the worker handle it.
 *
 * @param  array<string, mixed>  $changes
 */
function handleDelivery(array $changes = []): void
{
    receive($changes);
    runQueueWorker();

    expect(DB::table('failed_jobs')->count())->toBe(0);
}

/**
 * @return list<int> the numbers of the pull requests linked to an issue
 */
function linkedTo(Issue $issue): array
{
    return $issue->pullRequests()->get()->map(fn (PullRequest $pullRequest): int => $pullRequest->number)->all();
}

test('a pull request links by its branch, its title or its body', function (string $field, string $text) {
    handleDelivery([$field => $text]);

    expect(linkedTo($this->first))->toBe([7])
        ->and(linkedTo($this->second))->toBe([])
        ->and(PullRequest::query()->sole()->only(['repository_id', 'repository_name', 'number', 'title', 'url', 'state']))->toBe([
            'repository_id' => 1001,
            'repository_name' => 'example/demo',
            'number' => 7,
            'title' => $field === 'pull_request.title' ? $text : 'Stop the kettle leaking',
            'url' => 'https://github.example.com/example/demo/pull/7',
            'state' => PullRequestState::Open,
        ])
        ->and(PullRequest::query()->sole()->pull_request_updated_at->toDateTimeString())->toBe('2026-01-15 09:30:00');
})->with([
    'branch' => ['pull_request.head.ref', 'feature/hub-1-the-kettle'],
    'title' => ['pull_request.title', 'HUB-1: Stop the leak'],
    'body' => ['pull_request.body', 'Fixes HUB-1'],
]);

test('one pull request links to every issue it names, and one issue takes several', function () {
    handleDelivery(['pull_request.body' => 'HUB-2 and HUB-1']);
    handleDelivery(['pull_request.number' => 8, 'pull_request.title' => 'HUB-1: more']);

    expect(linkedTo($this->first))->toBe([7, 8])
        ->and(linkedTo($this->second))->toBe([7]);
});

test('the same number in another repository is another pull request', function () {
    handleDelivery(['pull_request.title' => 'HUB-1']);
    handleDelivery(['pull_request.title' => 'HUB-1', 'repository.id' => 1002, 'pull_request.head.repo.id' => 1002]);

    expect(linkedTo($this->first))->toBe([7, 7]);
});

test('an edit adds a link and removes none', function () {
    handleDelivery(['pull_request.title' => 'HUB-1']);
    handleDelivery(['action' => 'edited', 'pull_request.title' => 'HUB-2', 'pull_request.updated_at' => '2026-01-15T09:40:00Z']);
    handleDelivery(['action' => 'edited', 'pull_request.updated_at' => '2026-01-15T09:50:00Z']);

    expect(linkedTo($this->first))->toBe([7])
        ->and(linkedTo($this->second))->toBe([7])
        ->and(PullRequest::query()->sole()->title)->toBe('Stop the kettle leaking')
        ->and(DB::table('issue_pull_request')->count())->toBe(2);
});

test('nothing is kept of a pull request that names no issue, or only one that does not exist', function () {
    handleDelivery(['pull_request.body' => 'Fixes HUB-9 and DEMO-1']);

    expect(PullRequest::query()->count())->toBe(0)
        ->and(GitHubDelivery::query()->sole()->handled_at)->not->toBeNull();

    Issue::factory()->inProject($this->project)->count(7)->create();
    expect(DB::table('issue_pull_request')->count())->toBe(0);

    // It links on the pull request's next event.
    handleDelivery(['action' => 'edited', 'pull_request.body' => 'Fixes HUB-9 and DEMO-1']);
    expect(DB::table('issue_pull_request')->count())->toBe(1);
});

test('the state follows the pull request', function () {
    $states = [];

    foreach ([
        ['opened', 'open', true, false],
        ['ready_for_review', 'open', false, false],
        ['converted_to_draft', 'open', true, false],
        ['closed', 'closed', true, false],
        ['reopened', 'open', false, false],
        ['closed', 'closed', false, true],
    ] as $minute => [$action, $state, $draft, $merged]) {
        handleDelivery([
            'action' => $action,
            'pull_request.title' => 'HUB-1',
            'pull_request.state' => $state,
            'pull_request.draft' => $draft,
            'pull_request.merged' => $merged,
            'pull_request.updated_at' => "2026-01-15T09:4{$minute}:00Z",
        ]);
        $states[] = PullRequest::query()->sole()->state->value;
    }

    expect($states)->toBe(['draft', 'open', 'draft', 'closed', 'open', 'merged']);
});

test('a merged pull request stays merged when a later delivery does not say whether it is', function (bool $handledTogether) {
    $closed = ['action' => 'closed', 'pull_request.title' => 'HUB-1', 'pull_request.state' => 'closed'];
    $edited = [...$closed, 'action' => 'edited', 'pull_request.merged' => null, 'pull_request.updated_at' => '2026-01-15T09:40:00Z'];

    if ($handledTogether) {
        // The later one is handled first.
        receive($edited);
        receive([...$closed, 'pull_request.merged' => true]);
        runQueueWorker();
    } else {
        handleDelivery([...$closed, 'pull_request.merged' => true]);
        GitHubDelivery::query()->delete();
        handleDelivery($edited);
    }

    expect(PullRequest::query()->sole()->state)->toBe(PullRequestState::Merged)
        ->and(PullRequest::query()->sole()->pull_request_updated_at->toDateTimeString())->toBe('2026-01-15 09:40:00');
})->with(['after the row was merged' => [false], 'before there was a row' => [true]]);

test('an older delivery handled late does not undo a newer one', function () {
    handleDelivery(['pull_request.title' => 'HUB-1 new', 'pull_request.state' => 'closed', 'pull_request.updated_at' => '2026-01-15T09:40:00Z']);
    handleDelivery(['pull_request.title' => 'HUB-2 old', 'pull_request.draft' => true]);

    expect(PullRequest::query()->sole()->only(['title', 'state']))->toBe(['title' => 'HUB-1 new', 'state' => PullRequestState::Closed])
        // Old or not, it links what it names.
        ->and(linkedTo($this->second))->toBe([7]);
});

test('an older delivery does not undo a newer one once that has been cleared', function () {
    handleDelivery(['pull_request.title' => 'HUB-1 new', 'pull_request.state' => 'closed', 'pull_request.updated_at' => '2026-01-15T09:40:00Z']);
    GitHubDelivery::query()->delete();
    handleDelivery(['pull_request.title' => 'HUB-2 old']);

    expect(PullRequest::query()->sole()->title)->toBe('HUB-1 new')
        ->and(PullRequest::query()->sole()->state)->toBe(PullRequestState::Closed)
        ->and(linkedTo($this->second))->toBe([7]);
});

test('a newer delivery that names nothing gives the details, even when it is handled first', function () {
    receive(['pull_request.title' => 'Newer', 'pull_request.updated_at' => '2026-01-15T09:40:00Z']);
    receive(['pull_request.title' => 'HUB-1 older']);

    runQueueWorker();

    expect(PullRequest::query()->sole()->title)->toBe('Newer')
        ->and(linkedTo($this->first))->toBe([7]);
});

test('of two from the same second, the last to arrive wins', function (bool $together) {
    $changes = [['pull_request.title' => 'HUB-1 first'], ['pull_request.title' => 'HUB-1 second']];

    foreach ($changes as $change) {
        $together ? receive($change) : handleDelivery($change);
    }

    runQueueWorker();

    expect(PullRequest::query()->sole()->title)->toBe('HUB-1 second');
})->with(['one after the other' => [false], 'both waiting' => [true]]);

test('a renamed repository shows its new name', function () {
    handleDelivery(['pull_request.title' => 'HUB-1']);
    handleDelivery(['repository.full_name' => 'example/renamed', 'pull_request.updated_at' => '2026-01-15T09:40:00Z']);

    expect(PullRequest::query()->sole()->repository_name)->toBe('example/renamed');
});

test('linking leaves the issue and its history as they were', function () {
    $before = $this->first->refresh()->getAttributes();

    $this->travel(1)->days();
    handleDelivery(['pull_request.title' => 'HUB-1']);

    expect($this->first->refresh()->getAttributes())->toBe($before)
        ->and($this->first->fieldChanges()->count())->toBe(0);
});

test('a failure part-way leaves nothing', function () {
    $failed = false;
    DB::listen(function (QueryExecuted $query) use (&$failed): void {
        if (! $failed && str_starts_with($query->sql, 'insert into "issue_pull_request"')) {
            $failed = true;

            throw new RuntimeException('The link failed.');
        }
    });

    receive(['pull_request.title' => 'HUB-1']);
    runQueueWorker();

    expect($failed)->toBeTrue()
        ->and(PullRequest::query()->count())->toBe(0)
        ->and(DB::table('issue_pull_request')->count())->toBe(0)
        ->and(GitHubDelivery::query()->sole()->handled_at)->toBeNull();

    $this->travel(10)->seconds();
    runQueueWorker();

    expect(linkedTo($this->first))->toBe([7]);
});

test('links are added in issue id order, in one query', function () {
    $bindings = [];
    DB::listen(function (QueryExecuted $query) use (&$bindings): void {
        if (str_starts_with($query->sql, 'insert into "issue_pull_request"')) {
            $bindings[] = $query->bindings;
        }
    });

    // So that the database is likely to give the issue with the higher id first.
    $this->first->forceFill(['number' => 10])->save();

    handleDelivery(['pull_request.title' => 'HUB-2 and HUB-10']);

    // Each row is its time, then the issue, then the pull request.
    expect($bindings)->toHaveCount(1)
        ->and([$bindings[0][1], $bindings[0][4]])->toBe([$this->first->id, $this->second->id]);
});

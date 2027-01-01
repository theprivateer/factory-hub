<?php

use App\Jobs\HandlePullRequestDelivery;
use App\Models\GitHubDelivery;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->travelTo('2026-01-15 10:00:00');
    useGitHubWebhook();
    $this->id = (string) Str::uuid();
});

/**
 * Run something after each query whose SQL starts this way.
 */
function afterEachQuery(string $start, Closure $do): void
{
    DB::listen(function (QueryExecuted $query) use ($start, $do): void {
        if (str_starts_with($query->sql, $start)) {
            $do($query);
        }
    });
}

test('a delivery sent twice before the worker runs, and again after, is handled once', function () {
    $handled = 0;
    afterEachQuery('update "github_deliveries" set "handled_at"', function () use (&$handled): void {
        $handled++;
    });

    deliver(pullRequestPayload(), $this->id)->assertStatus(202);
    deliver(pullRequestPayload(), $this->id)->assertStatus(202);
    expect(DB::table('jobs')->count())->toBe(2);

    runQueueWorker();

    $delivery = GitHubDelivery::query()->sole();
    expect($delivery->handled_at?->toDateTimeString())->toBe('2026-01-15 10:00:00')
        ->and($handled)->toBe(1);

    $this->travel(1)->hours();
    deliver(pullRequestPayload(), $this->id)->assertOk()->assertExactJson(['message' => 'Already handled.']);
    expect(DB::table('jobs')->count())->toBe(0);

    // A job left over from before does nothing either.
    HandlePullRequestDelivery::dispatch($delivery->id);
    runQueueWorker();

    expect(GitHubDelivery::query()->sole()->handled_at?->toDateTimeString())->toBe('2026-01-15 10:00:00')
        ->and($handled)->toBe(1)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

test('two deliveries of the same pull request are both handled', function () {
    deliver(pullRequestPayload())->assertStatus(202);
    deliver(pullRequestPayload(['action' => 'edited']))->assertStatus(202);

    runQueueWorker();

    expect(GitHubDelivery::query()->whereNotNull('handled_at')->pluck('action')->all())->toEqualCanonicalizing(['opened', 'edited']);
});

// The tests share one connection, so two requests can't race. The unique index is what makes this hold when they do.
test('a copy that lands between the look-up and the insert makes no second record and no error', function () {
    $landed = false;
    afterEachQuery('select * from "github_deliveries" where ("delivery_id" = ?)', function () use (&$landed): void {
        if (! $landed) {
            $landed = true;
            GitHubDelivery::factory()->create(['delivery_id' => $this->id, 'title' => 'The first copy']);
        }
    });

    deliver(pullRequestPayload(), $this->id)->assertStatus(202);
    runQueueWorker();

    expect($landed)->toBeTrue()
        ->and(GitHubDelivery::query()->sole()->title)->toBe('The first copy')
        ->and(GitHubDelivery::query()->sole()->handled_at)->not->toBeNull();
});

// One query for them all, in id order: locking the job's own record first could deadlock two jobs.
test("all of a pull request's deliveries are locked together while one is handled, so that its jobs take turns", function () {
    $locks = [];
    deliver(pullRequestPayload(), $this->id);
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (str_ends_with($query->sql, 'for update')) {
            $locks[] = [$query->sql, $query->bindings, DB::transactionLevel()];
        }
    });
    // The tests run in a transaction of their own, and a lock taken only in that one would be let go at once.
    $outside = DB::transactionLevel();

    runQueueWorker();

    // The queue's own locks are on `jobs`.
    $locks = array_values(array_filter($locks, fn (array $lock): bool => str_contains($lock[0], 'github_deliveries')));

    expect($locks)->toBe([[
        'select * from "github_deliveries" where "repository_id" = ? and "number" = ? order by "id" asc for update',
        [1001, 7],
        $outside + 1,
    ]]);
});

test('a delivery whose handling keeps failing is handled when it is sent again', function () {
    $tries = 0;
    $failing = true;
    // After the update, so that this shows it's undone.
    afterEachQuery('update "github_deliveries" set "handled_at"', function () use (&$tries, &$failing): void {
        $tries++;
        throw_if($failing, RuntimeException::class, 'The handling failed.');
    });
    deliver(pullRequestPayload(), $this->id)->assertStatus(202);

    foreach ([0, 10, 60, 300, 900] as $try => $wait) {
        // A second early, the next try hasn't come.
        $this->travel(max($wait - 1, 0))->seconds();
        if ($wait > 0) {
            runQueueWorker();
            expect($tries)->toBe($try);
            $this->travel(1)->seconds();
        }

        runQueueWorker();
        expect($tries)->toBe($try + 1)
            ->and(GitHubDelivery::query()->sole()->handled_at)->toBeNull();
    }

    $failed = DB::table('failed_jobs')->sole();
    expect(DB::table('jobs')->count())->toBe(0)
        ->and($failed->exception)->toContain('The handling failed.')
        ->and(json_encode($failed))->not->toContain('kettle')->not->toContain("didn't seal")->not->toContain('example');

    $failing = false;
    deliver(pullRequestPayload(), $this->id)->assertStatus(202);
    runQueueWorker();

    expect(GitHubDelivery::query()->sole()->handled_at)->not->toBeNull();
});

test('when the job cannot be queued there is no record, whatever after_commit is set to', function (bool $afterCommit) {
    config(['queue.connections.database.after_commit' => $afterCommit]);
    $queued = 0;
    afterEachQuery('insert into "jobs"', function () use (&$queued): void {
        $queued++;

        throw new RuntimeException('The queue failed.');
    });

    deliver(pullRequestPayload())->assertInternalServerError();

    expect($queued)->toBe(1)
        ->and(GitHubDelivery::query()->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0);
})->with(['as it is' => [false], 'changed' => [true]]);

test('a job whose record has gone ends quietly', function () {
    deliver(pullRequestPayload())->assertStatus(202);
    GitHubDelivery::query()->delete();

    runQueueWorker();

    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

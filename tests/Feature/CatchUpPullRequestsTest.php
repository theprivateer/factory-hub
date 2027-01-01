<?php

use App\Actions\GitHub\CatchUpPullRequests;
use App\Actions\Issues\ChangeIssueStatus;
use App\Enums\CatchUpResult;
use App\Enums\IssueStatus;
use App\Enums\PullRequestState;
use App\Models\GitHubDelivery;
use App\Models\Issue;
use App\Models\Program;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\User;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->travelTo('2026-01-15 10:20:00');
    useGitHubWebhook();
    useGitHubApp();
    Sleep::fake();

    // What GitHub has, by path, such as `example/demo/pulls/7`. An object, so that onGitHub() can add to it.
    $this->onGitHub = new ArrayObject;
    fakeGitHub(fn (string $path) => $this->onGitHub[$path] ?? null);

    $this->logged = [];
    Event::listen(function (MessageLogged $event): void {
        $this->logged[] = [$event->level, $event->message, $event->context];
    });

    $this->project = Project::factory()->create(['key' => 'HUB']);
    [$this->first, $this->second] = Issue::factory()->inProject($this->project)->withStatus(IssueStatus::InReview)->count(2)->create()->all();
});

/** A pull request that has merged, as GitHub's API says it. */
const MERGED = ['state' => 'closed', 'merged' => true];

/** One closed without merging. */
const CLOSED = ['state' => 'closed'];

/**
 * A pull request as GitHub has it now. It names no issue unless the body or a change says so.
 *
 * @param  int  $minute  past nine, when it was last changed
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function answerOf(int $number, string $body, int $minute, array $changes = []): array
{
    return pullRequestAnswer([
        'number' => $number,
        'title' => 'Mend the kettle',
        'body' => $body,
        'html_url' => "https://github.example.com/example/demo/pull/{$number}",
        'head.ref' => 'mend-kettle',
        'updated_at' => sprintf('2026-01-15T09:%02d:00Z', $minute),
        ...$changes,
    ]);
}

/**
 * Have GitHub answer with a pull request.
 *
 * @param  array<string, mixed>  $changes
 */
function onGitHub(int $number, string $body, int $minute, array $changes = []): void
{
    test()->onGitHub["example/demo/pulls/{$number}"] = answerOf($number, $body, $minute, $changes);
}

/**
 * Send Hub a delivery, and leave it waiting for the worker.
 *
 * @param  array<string, mixed>  $changes  to the pull request
 */
function sendDelivery(string $action, int $number, string $body, int $minute, array $changes = []): void
{
    $pullRequest = answerOf($number, $body, $minute, $changes);
    unset($pullRequest['base']['repo']);

    deliver(pullRequestPayload(['action' => $action, 'pull_request' => $pullRequest]))->assertStatus(202);
}

/**
 * Send Hub a delivery and handle it.
 *
 * @param  array<string, mixed>  $changes
 */
function hubHears(string $action, int $number, string $body, int $minute, array $changes = []): void
{
    sendDelivery($action, $number, $body, $minute, $changes);
    runQueueWorker();

    expect(DB::table('failed_jobs')->count())->toBe(0);
}

/**
 * Run the command, and give back what it printed.
 *
 * @param  list<string>  $addresses
 */
function catchUp(array $addresses = [], int $exitCode = 0): string
{
    $status = Artisan::call('github:catch-up', ['url' => $addresses]);
    $output = Artisan::output();

    expect($status)->toBe($exitCode, $output);

    return trim($output);
}

function addressOf(int $number): string
{
    return "https://github.com/example/demo/pull/{$number}";
}

/**
 * @return array<int, bool> whether each of the issue's pull requests fixes it, by number
 */
function flagsOf(Issue $issue): array
{
    return $issue->pullRequests()->get()
        ->mapWithKeys(fn (PullRequest $pullRequest): array => [$pullRequest->number => $pullRequest->fixesIssue()])->all();
}

/**
 * @return array<string, list<mixed>> every row a catch-up could change
 */
function everyRow(): array
{
    return collect(['pull_requests', 'issue_pull_request', 'issues', 'issue_status_changes', 'programs', 'github_deliveries'])
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->get()->map(fn (stdClass $row): array => (array) $row)->sort()->values()->all()])
        ->all();
}

/**
 * @return list<string> the pull requests GitHub was asked for, in order
 */
function askedFor(): array
{
    return Http::recorded()
        ->map(fn (array $pair): string => Str::after($pair[0]->url(), 'https://api.github.com/'))
        ->filter(fn (string $path): bool => str_starts_with($path, 'repos/'))
        ->map(fn (string $path): string => Str::after($path, 'repos/'))
        ->values()->all();
}

test('a pull request that merged while Hub was down closes its issue, as GitHub', function () {
    hubHears('opened', 7, 'Fixes HUB-1', 10);
    onGitHub(7, 'Fixes HUB-1', 20, MERGED);

    expect(catchUp())->toBe('Read: 1.');

    expect($this->first->refresh()->status)->toBe(IssueStatus::Done)
        ->and($this->first->statusChanges()->sole()->actor->actorName())->toBe('GitHub')
        ->and($this->second->refresh()->status)->toBe(IssueStatus::InReview)
        ->and(PullRequest::query()->sole()->state)->toBe(PullRequestState::Merged)
        // The reading itself isn't kept.
        ->and(GitHubDelivery::query()->count())->toBe(1)
        ->and($this->logged)->toBe([]);
});

test('a second run changes nothing', function () {
    hubHears('opened', 7, 'Fixes HUB-1', 10);
    hubHears('opened', 8, 'Fixes HUB-2', 10);
    onGitHub(7, 'Fixes HUB-1', 20, MERGED);
    onGitHub(8, 'After HUB-2', 20, ['draft' => true]);
    onGitHub(9, 'Fixes HUB-2', 20, MERGED);
    $addresses = [addressOf(7), addressOf(8), addressOf(9)];
    catchUp($addresses);
    $before = everyRow();

    $this->travel(1)->hours();
    catchUp($addresses);
    catchUp();

    expect(everyRow())->toBe($before);
});

test('an issue reopened after a catch-up closed it stays open', function () {
    hubHears('opened', 7, 'Fixes HUB-1', 10);
    onGitHub(7, 'Fixes HUB-1', 20, MERGED);
    catchUp();
    app(ChangeIssueStatus::class)->handle(User::factory()->create(), $this->first->refresh(), IssueStatus::Todo);

    catchUp();
    catchUp([addressOf(7)]);
    onGitHub(7, 'Fixes HUB-1 for good', 30, MERGED);
    catchUp([addressOf(7)]);

    expect($this->first->refresh()->status)->toBe(IssueStatus::Todo)
        ->and(PullRequest::query()->sole()->pull_request_updated_at->toDateTimeString())->toBe('2026-01-15 09:30:00');
});

describe('which pull requests are read', function () {
    test('with no addresses, those that are open or drafts, in the order Hub first had them', function () {
        foreach ([9 => PullRequestState::Draft, 8 => PullRequestState::Merged, 7 => PullRequestState::Open, 6 => PullRequestState::Closed] as $number => $state) {
            PullRequest::factory()->create(['number' => $number, 'state' => $state, 'pull_request_updated_at' => '2026-01-15 09:00:00']);
            onGitHub($number, '', 10);
        }

        expect(catchUp())->toBe('Read: 2.')
            ->and(askedFor())->toBe(['example/demo/pulls/9', 'example/demo/pulls/7']);
    });

    test('with none of those, nothing is asked of GitHub', function () {
        PullRequest::factory()->create(['state' => PullRequestState::Merged]);

        expect(catchUp())->toBe('Read: 0.');
        Http::assertNothingSent();
    });

    test('each address given is read, whatever Hub has', function () {
        hubHears('opened', 3, 'Fixes HUB-1', 10);
        $fourth = Issue::factory()->inProject($this->project)->withStatus(IssueStatus::InReview)->create(['number' => 4]);
        hubHears('opened', 4, 'Fixes HUB-4', 10);
        hubHears('closed', 4, 'Fixes HUB-4', 11, CLOSED);

        onGitHub(1, 'Fixes HUB-2', 20);
        onGitHub(2, 'Fixes HUB-1', 20, MERGED);
        onGitHub(3, 'Fixes HUB-1', 20, MERGED);
        onGitHub(4, 'Fixes HUB-4', 20, MERGED);
        onGitHub(5, 'Nothing named.', 20);
        onGitHub(6, 'Fixes HUB-2', 20, ['head.repo.id' => 1002]);

        $output = catchUp([
            addressOf(1), addressOf(2), 'https://example.com/example/demo/pull/9', addressOf(3), addressOf(4).'/files?w=1#diff',
            addressOf(5), addressOf(6), 'https://GITHUB.com/Example/Demo/pull/1',
        ], exitCode: 1);

        expect($output)->toBe(<<<'TEXT'
            https://example.com/example/demo/pull/9: not a pull request's address
            example/demo#5: names no issue
            example/demo#6: from a fork
            Read: 4. Names no issue: 1. From a fork: 1. Not a pull request's address: 1.
            TEXT)
            ->and(askedFor())->toBe(array_map(fn (int $number): string => "example/demo/pulls/{$number}", range(1, 6)))
            ->and(PullRequest::query()->orderBy('number')->get()->mapWithKeys(fn (PullRequest $pullRequest): array => [$pullRequest->number => $pullRequest->state->value])->all())
            ->toBe([1 => 'open', 2 => 'merged', 3 => 'merged', 4 => 'merged'])
            ->and(flagsOf($this->second))->toBe([1 => true])
            ->and($fourth->refresh()->status)->toBe(IssueStatus::Done)
            ->and($this->first->refresh()->status)->toBe(IssueStatus::Done);
    });

    test('one that had merged before Hub heard of it is linked as a fix, and closes nothing', function () {
        onGitHub(7, 'Fixes HUB-1', 20, MERGED);

        expect(catchUp([addressOf(7)]))->toBe('Read: 1.');

        expect(flagsOf($this->first))->toBe([7 => true])
            ->and(PullRequest::query()->sole()->state)->toBe(PullRequestState::Merged)
            ->and($this->first->refresh()->status)->toBe(IssueStatus::InReview)
            ->and($this->first->statusChanges()->count())->toBe(0);
    });

    test("anything but a pull request's address is refused, without asking GitHub", function (string $address) {
        expect(catchUp([$address], exitCode: 1))->toBe("{$address}: not a pull request's address\nRead: 0. Not a pull request's address: 1.");
        Http::assertNothingSent();
    })->with([
        'http' => 'http://github.com/example/demo/pull/7',
        'another host' => 'https://github.com.example.com/example/demo/pull/7',
        'a name before the host' => 'https://github.com@example.com/example/demo/pull/7',
        'an issue' => 'https://github.com/example/demo/issues/7',
        'no number' => 'https://github.com/example/demo/pull/',
        'text after the number' => 'https://github.com/example/demo/pull/7x',
        'nought' => 'https://github.com/example/demo/pull/0',
        'a number too big to store' => 'https://github.com/example/demo/pull/99999999999999999999',
        'a path that climbs' => 'https://github.com/example/../pull/7',
        'text before it' => 'see https://github.com/example/demo/pull/7',
        'a name as Hub shows it' => 'example/demo#7',
        'console markup' => '<info>example</info>',
    ]);

    test('a bad address does not take the place of a pull request with that name', function () {
        onGitHub(7, 'Fixes HUB-1', 20);

        catchUp(['example/demo#7', addressOf(7)], exitCode: 1);

        expect(flagsOf($this->first))->toBe([7 => true]);
    });

    test('the action gives back a result for each, in the order given, with merged ones in their place', function () {
        onGitHub(7, 'Fixes HUB-1', 20, MERGED);
        onGitHub(8, 'Fixes HUB-1', 20);

        expect(app(CatchUpPullRequests::class)->handle([addressOf(7), 'nothing', addressOf(8)]))->toBe([
            'results' => [
                ['name' => 'example/demo#7', 'result' => CatchUpResult::Read, 'reason' => null],
                ['name' => 'nothing', 'result' => CatchUpResult::BadAddress, 'reason' => null],
                ['name' => 'example/demo#8', 'result' => CatchUpResult::Read, 'reason' => null],
            ],
            'stopped' => null,
        ]);
    });
});

describe('a delivery before, with or after the reading', function () {
    test('a newer delivery that is stored gives the details and the flags', function (bool $isHandled) {
        hubHears('opened', 7, 'After HUB-1', 10);
        sendDelivery('edited', 7, 'Fixes HUB-1', 30, ['title' => 'Newer']);
        if ($isHandled) {
            runQueueWorker();
        }
        onGitHub(7, 'After HUB-1, fixes HUB-2', 20, ['title' => 'Older', 'draft' => true]);

        catchUp();

        expect(PullRequest::query()->sole()->only(['title', 'state']))->toBe(['title' => 'Newer', 'state' => PullRequestState::Open])
            ->and(flagsOf($this->first))->toBe([7 => true])
            ->and(flagsOf($this->second))->toBe([7 => false]);
    })->with(['handled' => true, 'waiting' => false]);

    test('of a delivery and a reading from the same second, the reading is the later', function (bool $isHandled) {
        hubHears('opened', 7, 'After HUB-1', 10);
        sendDelivery('edited', 7, 'Fixes HUB-1', 20, ['title' => 'The delivery']);
        if ($isHandled) {
            runQueueWorker();
        }
        onGitHub(7, 'After HUB-1, fixes HUB-2', 20, ['title' => 'The reading', 'draft' => true]);

        catchUp();

        expect(PullRequest::query()->sole()->only(['title', 'state']))->toBe(['title' => 'The reading', 'state' => PullRequestState::Draft])
            ->and(flagsOf($this->first))->toBe([7 => false])
            ->and(flagsOf($this->second))->toBe([7 => true]);
    })->with(['handled' => true, 'waiting' => false]);

    test("the merge's own delivery, not handled yet, decides what is fixed, and closes the issue once", function (bool $hasRow, bool $jobIsLost, int $minute) {
        if ($hasRow) {
            hubHears('opened', 7, 'After HUB-1', 10);
        }
        sendDelivery('closed', 7, 'Fixes HUB-1', 20, MERGED);
        if ($jobIsLost) {
            DB::table('jobs')->delete();
        }
        onGitHub(7, 'After HUB-1, fixes HUB-2', $minute, MERGED);

        catchUp([addressOf(7)]);
        $after = fn (): array => [$this->first->refresh()->status, $this->second->refresh()->status, flagsOf($this->first), flagsOf($this->second), $this->first->statusChanges()->count()];
        $expected = [IssueStatus::Done, IssueStatus::InReview, [7 => true], [7 => false], 1];
        expect($after())->toBe($expected);

        runQueueWorker();
        expect($after())->toBe($expected)
            ->and(DB::table('failed_jobs')->count())->toBe(0);
    })->with(['with a row' => true, 'with none' => false])
        ->with(['waiting' => false, 'its job lost' => true])
        ->with(['edited since' => 30, 'from the same second' => 20]);

    test('with no delivery that says it merged, what the pull request says now decides', function (bool $areCleared) {
        hubHears('opened', 7, 'Fixes HUB-1', 10);
        if ($areCleared) {
            GitHubDelivery::query()->delete();
        }
        onGitHub(7, 'After HUB-1, fixes HUB-2', 30, MERGED);

        catchUp();

        expect($this->first->refresh()->status)->toBe(IssueStatus::InReview)
            ->and($this->second->refresh()->status)->toBe(IssueStatus::Done)
            ->and([flagsOf($this->first), flagsOf($this->second)])->toBe([[7 => false], [7 => true]]);
    })->with(['the others are stored' => false, 'the others were cleared' => true]);

    test('a delivery that comes after the reading undoes nothing', function (string $action, int $minute, array $changes) {
        hubHears('opened', 7, 'Fixes HUB-1', 10);
        onGitHub(7, 'Fixes HUB-1', 30, [...MERGED, 'title' => 'The reading']);
        catchUp();

        hubHears($action, 7, 'Fixes HUB-2', $minute, $changes);

        expect(PullRequest::query()->sole()->only(['title', 'state']))->toBe(['title' => 'The reading', 'state' => PullRequestState::Merged])
            ->and([flagsOf($this->first), flagsOf($this->second)])->toBe([[7 => true], [7 => false]])
            ->and($this->first->statusChanges()->count())->toBe(1)
            ->and($this->second->refresh()->status)->toBe(IssueStatus::InReview);
    })->with([
        'an earlier edit' => ['edited', 20, []],
        "the merge's own" => ['closed', 25, MERGED],
    ]);
});

describe('two that fix one issue', function () {
    test('it closes when one merged and the other was closed, in either order', function (int $merged, int $closed) {
        hubHears('opened', 7, 'Fixes HUB-1', 10);
        hubHears('opened', 8, 'Fixes HUB-1', 10);
        onGitHub($merged, 'Fixes HUB-1', 20, MERGED);
        onGitHub($closed, 'Fixes HUB-1', 21, CLOSED);

        catchUp();

        expect($this->first->refresh()->status)->toBe(IssueStatus::Done)
            ->and($this->first->statusChanges()->count())->toBe(1);
    })->with([[7, 8], [8, 7]]);

    test('it closes once when both merged', function () {
        foreach ([7, 8] as $number) {
            hubHears('opened', $number, 'Fixes HUB-1', 10);
            onGitHub($number, 'Fixes HUB-1', 20 + $number, MERGED);
        }

        catchUp();

        expect($this->first->refresh()->status)->toBe(IssueStatus::Done)
            ->and($this->first->statusChanges()->count())->toBe(1);
    });

    test('it stays open while one of them does', function () {
        foreach ([7, 8] as $number) {
            hubHears('opened', $number, 'Fixes HUB-1', 10);
        }
        onGitHub(7, 'Fixes HUB-1', 20, MERGED);
        onGitHub(8, 'Fixes HUB-1', 20);

        catchUp();

        expect($this->first->refresh()->status)->toBe(IssueStatus::InReview);
    });
});

test('what else changed is kept', function (array $before, array $now, PullRequestState $state) {
    hubHears('opened', 7, 'Fixes HUB-1', 10, $before);
    onGitHub(7, 'Fixes HUB-1', 20, ['title' => 'Mend the lid', ...$now]);

    catchUp([addressOf(7)]);

    expect(PullRequest::query()->sole()->only(['title', 'state']))->toBe(['title' => 'Mend the lid', 'state' => $state])
        ->and($this->first->refresh()->status)->toBe(IssueStatus::InReview);
})->with([
    'a draft made ready' => [['draft' => true], [], PullRequestState::Open],
    'a close' => [[], CLOSED, PullRequestState::Closed],
    'a reopen' => [CLOSED, [], PullRequestState::Open],
]);

test('one linked before Hub kept which issues are fixed has that kept now', function () {
    hubHears('opened', 7, 'Fixes HUB-1', 10);
    DB::table('issue_pull_request')->update(['fixes' => false]);
    GitHubDelivery::query()->delete();
    onGitHub(7, 'Fixes HUB-1', 10);

    catchUp();

    expect(flagsOf($this->first))->toBe([7 => true]);
});

test('an answer with no draft in it is not a draft', function () {
    $answer = answerOf(7, 'Fixes HUB-1', 20);
    unset($answer['draft']);
    $this->onGitHub['example/demo/pulls/7'] = $answer;

    catchUp([addressOf(7)]);

    expect(PullRequest::query()->sole()->state)->toBe(PullRequestState::Open);
});

describe('whose pull request it is', function () {
    test("one in another account's repository is refused, and nothing of it is kept", function (bool $isMerged) {
        onGitHub(7, 'Fixes HUB-1', 20, ['base.repo.owner.id' => 9999, ...($isMerged ? MERGED : [])]);

        expect(catchUp([addressOf(7)], exitCode: 1))->toBe("example/demo#7: failed. Its repository doesn't belong to the account the GitHub App is installed on.\nRead: 0. Failed: 1.")
            ->and(PullRequest::query()->count())->toBe(0);
    })->with([false, true]);

    test("another repository's with the old name changes nothing", function () {
        hubHears('opened', 7, 'Fixes HUB-1', 10);
        $before = everyRow();
        onGitHub(7, 'Fixes HUB-1, fixes HUB-2', 20, [...MERGED, 'base.repo.id' => 1009, 'head.repo.id' => 1009]);

        expect(catchUp(exitCode: 1))->toBe("example/demo#7: failed. Another repository has that name now.\nRead: 0. Failed: 1.")
            ->and(everyRow())->toBe($before);
    });

    test('two that Hub has under one name are both read', function () {
        PullRequest::factory()->create(['number' => 7, 'repository_id' => 1009]);
        PullRequest::factory()->create(['number' => 7, 'pull_request_updated_at' => '2026-01-15 09:00:00']);
        onGitHub(7, 'Fixes HUB-1', 20);

        expect(catchUp(exitCode: 1))->toContain('Read: 1. Failed: 1.')
            ->and(flagsOf($this->first))->toBe([7 => true]);
    });
});

describe('when something goes wrong', function () {
    beforeEach(function () {
        foreach ([7, 8] as $number) {
            hubHears('opened', $number, 'After HUB-1', 10);
        }
        onGitHub(8, 'Fixes HUB-1', 20);
    });

    test('one that fails does not stop the next', function (Closure $response, string $line, int $tries) {
        $this->onGitHub['example/demo/pulls/7'] = $response;

        expect(catchUp(exitCode: 1))->toBe("example/demo#7: failed. {$line}\nRead: 1. Failed: 1.")
            ->and(array_values(array_unique(askedFor())))->toBe(['example/demo/pulls/7', 'example/demo/pulls/8'])
            ->and(flagsOf($this->first))->toBe([7 => false, 8 => true])
            ->and($this->logged)->toBe([['warning', 'Catching up with GitHub failed.', ['counts' => ['failed' => 1, 'read' => 1], 'reasons' => [$line]]]]);
        Sleep::assertSleptTimes($tries - 1);
    })->with([
        'GitHub in trouble' => [fn () => fn () => Http::response('The lid', 502), 'GitHub is having trouble (502).', 3],
        'no connection' => [fn () => fn (Request $request) => Http::failedConnection()($request), "GitHub couldn't be reached.", 3],
        'an odd answer' => [fn () => fn () => Http::response(['message' => 'The lid'], 422), 'GitHub gave an answer Hub has no use for (422).', 1],
        'not JSON' => [fn () => fn () => Http::response('The lid'), "GitHub's answer couldn't be read: it isn't JSON.", 1],
        'fields missing or wrong' => [
            fn () => fn () => Http::response(answerOf(7, 'The lid', 20, ['title' => ['The lid'], 'base.repo' => null, 'updated_at' => 'The lid'])),
            "GitHub's answer couldn't be read: base.repo.id, base.repo.full_name, title, updated_at, base.repo.owner.id.", 1,
        ],
        'sent to an address without TLS' => [fn () => fn () => Http::response('', 301, ['Location' => 'http://api.github.com/repositories/1001/pulls/7']), "GitHub sent Hub to another address that it won't follow.", 1],
    ]);

    test('it is tried 3 times, a second apart, and read if one of those works', function () {
        $tries = 0;
        $this->onGitHub['example/demo/pulls/7'] = function () use (&$tries) {
            return ++$tries < 3 ? Http::response('', 503) : Http::response(answerOf(7, 'Fixes HUB-1', 20));
        };

        expect(catchUp())->toBe('Read: 2.');
        Sleep::assertSequence([Sleep::for(1)->second(), Sleep::for(1)->second()]);
    });

    test('a refusal stops the run, and says when to try again if it is a limit', function (int $status, array $headers, string $reason) {
        $this->onGitHub['example/demo/pulls/7'] = fn () => Http::response(['message' => 'The lid'], $status, $headers);

        $output = catchUp(exitCode: 1);

        expect($output)->toContain("example/demo#7: failed. {$reason}\n", 'example/demo#8: not tried', 'Read: 0. Failed: 1. Not tried: 1.')
            ->and(preg_replace('/\s+/', ' ', $output))->toContain("Stopped early. {$reason}")
            ->and(askedFor())->toBe(['example/demo/pulls/7'])
            ->and($this->logged)->toHaveCount(1)
            ->and($this->logged[0][2])->toBe(['counts' => ['failed' => 1, 'not_tried' => 1], 'reasons' => [$reason]]);
        Sleep::assertNeverSlept();
    })->with([
        '401' => [401, [], "GitHub refused Hub (401). Check the app's permissions and that it's still installed. If it's a limit, wait at least a minute."],
        '403' => [403, [], "GitHub refused Hub (403). Check the app's permissions and that it's still installed. If it's a limit, wait at least a minute."],
        '403 with requests left' => [403, ['x-ratelimit-remaining' => '9', 'x-ratelimit-reset' => '1768476600'], "GitHub refused Hub (403). Check the app's permissions and that it's still installed. If it's a limit, wait at least a minute."],
        '403 with a wait' => [403, ['retry-after' => '120', 'x-ratelimit-remaining' => '0', 'x-ratelimit-reset' => '1768476600'], "GitHub's limit is reached (403). Try again after 2026-01-15 10:22:00 UTC."],
        '403 with none left' => [403, ['x-ratelimit-remaining' => '0', 'x-ratelimit-reset' => '1768476600'], "GitHub's limit is reached (403). Try again after 2026-01-15 11:30:00 UTC."],
        '429' => [429, [], "GitHub's limit is reached (429). Try again after 2026-01-15 10:21:00 UTC."],
        '429 with a wait that is no number' => [429, ['retry-after' => 'The lid'], "GitHub's limit is reached (429). Try again after 2026-01-15 10:21:00 UTC."],
    ]);

    test('what was read before it stopped is applied, a merge included', function () {
        onGitHub(7, 'Fixes HUB-1', 20, MERGED);
        $this->onGitHub['example/demo/pulls/8'] = fn () => Http::response('', 429);

        catchUp(exitCode: 1);

        expect($this->first->refresh()->status)->toBe(IssueStatus::Done);
    });

    test('3 in a row that GitHub does not answer stop the run', function () {
        foreach ([9, 10] as $number) {
            hubHears('opened', $number, 'After HUB-1', 10);
        }
        foreach ([7, 8, 9] as $number) {
            $this->onGitHub["example/demo/pulls/{$number}"] = fn () => Http::response('', 500);
        }

        expect(catchUp(exitCode: 1))->toContain('example/demo#10: not tried', 'Failed: 3. Not tried: 1.')
            ->and(askedFor())->not->toContain('example/demo/pulls/10');
    });

    test('3 that are not in a row do not', function () {
        foreach ([9, 10, 11] as $number) {
            hubHears('opened', $number, 'After HUB-1', 10);
        }
        foreach ([7, 9, 10] as $number) {
            $this->onGitHub["example/demo/pulls/{$number}"] = fn () => Http::response('', 500);
        }
        onGitHub(11, 'After HUB-1', 20);

        expect(catchUp(exitCode: 1))->toContain('Read: 2. Failed: 3.')->not->toContain('Stopped');
    });

    test('one that is not found fails the run only when it was asked for', function () {
        $this->onGitHub['example/demo/pulls/7'] = fn () => Http::response(['message' => 'Not Found'], 404);

        expect(catchUp())->toBe("example/demo#7: not found\nRead: 1. Not found: 1.")
            ->and($this->logged)->toBe([])
            ->and(catchUp([addressOf(7), addressOf(8)], exitCode: 1))->toBe("example/demo#7: not found\nRead: 1. Not found: 1.")
            ->and($this->logged)->toHaveCount(1)
            ->and(PullRequest::query()->where('number', 7)->sole()->state)->toBe(PullRequestState::Open);
    });

    test('a renamed repository is followed to its new address, and its new name is kept', function () {
        $this->onGitHub['example/demo/pulls/7'] = fn () => Http::response('', 301, ['Location' => 'https://api.github.com/repos/example/renamed/pulls/7']);
        $this->onGitHub['example/renamed/pulls/7'] = answerOf(7, 'Fixes HUB-1', 20, ['base.repo.full_name' => 'example/renamed']);

        expect(catchUp())->toBe('Read: 2.')
            ->and(PullRequest::query()->where('number', 7)->sole()->repository_name)->toBe('example/renamed');
    });

    test('3 redirects are followed and a fourth is not', function (int $redirects, int $exitCode) {
        $this->onGitHub['example/demo/pulls/7'] = fn () => Http::response('', 301, ['Location' => 'https://api.github.com/repos/hop/1']);
        foreach (range(1, $redirects) as $hop) {
            $this->onGitHub["hop/{$hop}"] = $hop < $redirects
                ? fn () => Http::response('', 301, ['Location' => 'https://api.github.com/repos/hop/'.($hop + 1)])
                : answerOf(7, 'Fixes HUB-1', 20);
        }

        catchUp(exitCode: $exitCode);

        expect(flagsOf($this->first))->toBe([7 => $exitCode === 0, 8 => true]);
    })->with([[3, 0], [4, 1]]);

    test('one the database refuses is undone, and the next is still saved', function () {
        DB::statement("alter table pull_requests add constraint refuses check (title <> 'The secret lid')");
        onGitHub(7, 'Fixes HUB-1, fixes HUB-2', 20, ['title' => 'The secret lid']);

        $reason = "Hub couldn't save it (Illuminate\Database\QueryException).";
        expect(catchUp(exitCode: 1))->toBe("example/demo#7: failed. {$reason}\nRead: 1. Failed: 1.")
            ->and(PullRequest::query()->where('number', 7)->sole()->title)->toBe('Mend the kettle')
            ->and(flagsOf($this->first))->toBe([7 => false, 8 => true])
            ->and(flagsOf($this->second))->toBe([])
            ->and($this->logged[0][2]['reasons'])->toBe([$reason]);
    });

    test('a failure while closing undoes the merge, so that the next run closes the issue', function () {
        onGitHub(7, 'Fixes HUB-2', 20, MERGED);
        $fails = true;
        DB::listen(function (QueryExecuted $query) use (&$fails): void {
            if ($fails && str_starts_with($query->sql, 'insert into "issue_status_changes"')) {
                $fails = false;
                throw new RuntimeException('The secret lid');
            }
        });

        expect(catchUp(exitCode: 1))->toContain("Hub couldn't save it (RuntimeException).")->not->toContain('lid')
            ->and(PullRequest::query()->where('number', 7)->sole()->state)->toBe(PullRequestState::Open)
            ->and(Program::query()->count())->toBe(0);

        catchUp();
        expect($this->second->refresh()->status)->toBe(IssueStatus::Done);
    });

    test('with no app set up, or half of one, it explains itself and asks GitHub nothing', function (array $config, string $reason, array $addresses) {
        config($config);

        $output = preg_replace('/\s+/', ' ', catchUp($addresses, exitCode: 1));

        expect($output)->toContain("Stopped early. {$reason}", 'Not tried: 2.')
            ->and($this->logged)->toBe([['warning', 'Catching up with GitHub failed.', ['counts' => ['not_tried' => 2], 'reasons' => [$reason]]]]);
        Http::assertNothingSent();
    })->with([
        'neither setting' => [['services.github.app_client_id' => null, 'services.github.app_private_key' => null], 'Set GITHUB_APP_CLIENT_ID and GITHUB_APP_PRIVATE_KEY first (docs/github-app.md, step 4).'],
        'no key' => [['services.github.app_private_key' => null], 'Set GITHUB_APP_PRIVATE_KEY first (docs/github-app.md, step 4).'],
        'a bad key' => [['services.github.app_private_key' => 'bad'], "GITHUB_APP_PRIVATE_KEY isn't an RSA private key in base64 (docs/github-app.md, step 4)."],
    ])->with(['by itself' => [[]], 'with addresses' => [['https://github.com/example/demo/pull/7', 'https://github.com/example/demo/pull/8']]]);

    test('a bad key is reported even with nothing to read', function () {
        config(['services.github.app_private_key' => 'bad']);
        PullRequest::query()->delete();

        expect(catchUp(exitCode: 1))->toContain('GITHUB_APP_PRIVATE_KEY');
    });
});

test('when Hub cannot sign in, nothing is tried', function () {
    PullRequest::factory()->create(['number' => 7]);
    Http::swap(new Factory);
    Http::preventStrayRequests();
    fakeGitHub(fn () => null, ['installations' => fn () => Http::response([])]);

    $output = catchUp(exitCode: 1);

    expect($output)->toContain('example/demo#7: not tried', "The GitHub App isn't installed on any account.")
        ->and(askedFor())->toBe([]);
});

test('no key, token or text of a pull request is printed, logged or thrown, whatever happens', function () {
    DB::statement('alter table pull_requests add constraint refuses check (number <> 8)');
    $secret = ['title' => 'Hidden title HUB-1', 'head.ref' => 'feature/hub-1-hidden-branch'];
    onGitHub(1, 'Hidden body', 20, $secret);
    onGitHub(2, 'Hidden body', 20, [...$secret, ...MERGED]);
    onGitHub(3, 'Hidden body', 20, [...$secret, 'head.repo.id' => 1002]);
    onGitHub(4, 'Hidden body', 20, [...$secret, 'base.repo.owner.id' => 9999]);
    onGitHub(5, 'Hidden body', 20, [...$secret, 'state' => 'Hidden state']);
    onGitHub(8, 'Hidden body', 20, $secret);
    $this->onGitHub['example/demo/pulls/9'] = fn () => Http::response('Hidden answer', 500);
    $this->onGitHub['example/demo/pulls/10'] = fn (Request $request) => Http::failedConnection('Hidden '.$request->header('Authorization')[0])($request);
    $this->onGitHub['example/demo/pulls/11'] = fn () => Http::response(['message' => 'Hidden answer'], 403, ['retry-after' => 'Hidden']);

    $output = catchUp(array_map(addressOf(...), [1, 2, 3, 4, 5, 8, 9, 10, 11, 12]), exitCode: 1);

    $seen = $output.json_encode($this->logged, JSON_THROW_ON_ERROR);
    expect($output)->toContain('Read: 2. From a fork: 1. Failed: 6. Not tried: 1.')
        ->and($this->logged)->toHaveCount(1)
        ->and(json_encode($this->logged))->not->toContain('example');

    // One at a time, as `not` with several passes when only one of them is missing.
    foreach (['idden', GITHUB_TEST_TOKEN, 'Bearer', 'eyJ', GITHUB_TEST_CLIENT_ID, ...str_split(config('services.github.app_private_key'), 40)] as $secret) {
        expect($seen)->not->toContain($secret);
    }
});

// Real races can't be tested, as the tests share one connection, so these go by the queries.
describe('locks', function () {
    /**
     * @return list<string> what's locked and linked while something runs, in order
     */
    function locksWhile(Closure $run): array
    {
        $steps = [];
        $outside = DB::transactionLevel();
        DB::listen(function (QueryExecuted $query) use (&$steps, $outside): void {
            if (preg_match('/\Aselect .* from "(\w+)" .*for update\z/', $query->sql, $table) === 1 && $table[1] !== 'jobs') {
                expect(DB::transactionLevel())->toBeGreaterThan($outside);
                $steps[] = $table[1];
            } elseif (str_starts_with($query->sql, 'insert into "issue_pull_request"')) {
                $steps[] = 'link';
            }
        });
        $run();

        return $steps;
    }

    test('the job and the command lock in the same order: deliveries, pull request, issues, then links', function (bool $byJob) {
        hubHears('opened', 7, 'After HUB-1', 10);
        onGitHub(7, 'Fixes HUB-1', 20, MERGED);
        if ($byJob) {
            sendDelivery('closed', 7, 'Fixes HUB-1', 20, MERGED);
        }

        $steps = locksWhile($byJob ? runQueueWorker(...) : fn () => catchUp());

        // Closing the issue locks it again, while it's already held.
        expect(array_slice($steps, 0, 4))->toBe(['github_deliveries', 'pull_requests', 'issues', 'link'])
            ->and(array_unique(array_slice($steps, 4)))->toBe(['issues'])
            ->and($this->first->refresh()->status)->toBe(IssueStatus::Done);
    })->with(['the job' => true, 'the command' => false]);

    test('a merge that is saved while the reading waits for the row closes nothing again', function () {
        hubHears('opened', 7, 'Fixes HUB-1', 10);
        onGitHub(7, 'Fixes HUB-1', 20, MERGED);
        $done = false;
        // Another worker's merge, and the issue then reopened, just before the row is locked.
        DB::listen(function (QueryExecuted $query) use (&$done): void {
            if (! $done && str_contains($query->sql, 'from "github_deliveries"') && str_ends_with($query->sql, 'for update')) {
                $done = true;
                DB::table('pull_requests')->update(['state' => 'merged']);
            }
        });

        catchUp();

        expect($done)->toBeTrue()
            ->and($this->first->refresh()->status)->toBe(IssueStatus::InReview);
    });

    test('GitHub is never asked inside a transaction', function () {
        $outside = DB::transactionLevel();
        $levels = [];
        foreach ([7, 8] as $number) {
            hubHears('opened', $number, 'Fixes HUB-1', 10);
            $this->onGitHub["example/demo/pulls/{$number}"] = function () use (&$levels, $number) {
                $levels[] = DB::transactionLevel();

                return Http::response(answerOf($number, 'Fixes HUB-1', 20));
            };
        }

        catchUp();

        expect($levels)->toBe([$outside, $outside]);
    });
});

describe('the schedule', function () {
    function catchUpTask(): ScheduledEvent
    {
        return collect(app(Schedule::class)->events())->sole(fn (ScheduledEvent $event): bool => $event->description === 'catch-up-pull-requests');
    }

    // Not run here: a scheduled command is a process of its own, which wouldn't use the test database.
    test('it runs every hour, one at a time', function () {
        $task = catchUpTask();

        expect($task->expression)->toBe('20 * * * *')
            ->and($task->command)->toEndWith('github:catch-up')
            ->and($task->withoutOverlapping)->toBeTrue()
            ->and($task->expiresAt)->toBe(60);
    });

    test('it is skipped only when neither setting is set', function (?string $clientId, ?string $key, bool $runs) {
        config(['services.github.app_client_id' => $clientId, 'services.github.app_private_key' => $key]);

        expect(catchUpTask()->filtersPass(app()))->toBe($runs);
    })->with([
        'neither' => [null, null, false],
        'both empty' => ['', '', false],
        'only the client ID' => ['made-up', null, true],
        'only the key' => [null, 'made-up', true],
        'both' => ['made-up', 'made-up', true],
    ]);
});

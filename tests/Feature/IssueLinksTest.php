<?php

use App\Actions\Issues\ChangeIssueStatus;
use App\Actions\Issues\CreateIssue;
use App\Actions\Issues\LinkIssues;
use App\Actions\Issues\MoveIssue;
use App\Actions\Issues\ReplaceOriginal;
use App\Actions\Issues\UnlinkIssues;
use App\Contracts\Actor;
use App\Enums\IssueField;
use App\Enums\IssueLinkType;
use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\IssueChange;
use App\Models\IssueLink;
use App\Models\Program;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->project = Project::factory()->create(['key' => 'HUB']);
    $this->other = Project::factory()->create(['key' => 'CTLN']);
    $this->person = User::factory()->create();

    $this->make = fn (?Project $project = null, IssueStatus $status = IssueStatus::Triage): Issue => app(CreateIssue::class)
        ->handle($this->person, $project ?? $this->project, $this->person, 'An issue', status: $status);

    $this->link = fn (Issue $issue, IssueLinkType $type, Issue $other): IssueLink => app(LinkIssues::class)
        ->handle($this->person, $issue, $type, $other);

    $this->unlink = fn (Issue $issue, IssueLinkType $type, Issue $other): bool => app(UnlinkIssues::class)
        ->handle($this->person, $issue, $type, $other);

    $this->a = ($this->make)();
    $this->b = ($this->make)($this->other);
});

/**
 * The identifiers of the issues an issue has a kind of link to, as a fresh copy of it reads them.
 *
 * @return list<string>
 */
function linkedAs(Issue $issue, IssueLinkType $type): array
{
    return $issue->fresh()->issuesLinkedAs($type)->map(fn (Issue $linked): string => $linked->identifier())->values()->all();
}

/**
 * The stored links, as `[from, type, to]`.
 *
 * @return list<array{int, string, int}>
 */
function storedLinks(): array
{
    return IssueLink::query()->orderBy('id')->get()
        ->map(fn (IssueLink $link): array => [$link->issue_id, $link->type->value, $link->related_issue_id])
        ->all();
}

/**
 * An issue's kept links added and removed, oldest first, as `[old value, new value]`.
 *
 * @return list<array{string|null, string|null}>
 */
function keptLinks(Issue $issue): array
{
    return $issue->fieldChanges()->where('field', IssueField::Link)->get()
        ->map(fn (IssueChange $change): array => [$change->old_value, $change->new_value])
        ->all();
}

/**
 * The ids in each query that locked several issues before the first write.
 *
 * @return list<list<int>>
 */
function issuesReadTogetherFirst(Closure $change): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $change();
    DB::disableQueryLog();

    $reads = collect(DB::getQueryLog())->pluck('query')
        ->takeUntil(fn (string $sql): bool => preg_match('/^(insert|update|delete)/', $sql) === 1)
        ->map(fn (string $sql): ?string => preg_match('/from "issues" where "issues"."id" in \(([\d, ]+)\) order by "id" asc for update/', $sql, $found) === 1 ? $found[1] : null)
        ->filter();

    return $reads->map(fn (string $ids): array => collect(explode(', ', $ids))->map(fn (string $id): int => (int) $id)->sort()->values()->all())
        ->values()->all();
}

dataset('link types', IssueLinkType::cases());

test('each type shows from both ends and is one row', function (IssueLinkType $type) {
    $link = ($this->link)($this->a, $type, $this->b);

    expect($link->wasRecentlyCreated)->toBeTrue()
        ->and(linkedAs($this->a, $type))->toBe(['CTLN-1'])
        ->and(linkedAs($this->b, $type->inverse()))->toBe(['HUB-1'])
        ->and(IssueLink::query()->count())->toBe(1)
        ->and($link->type->isStored())->toBeTrue();
})->with('link types');

test('a link added and removed is kept on both issues, each from its own end, with who and when', function (IssueLinkType $type, Actor $actor, bool $fromTheOtherEnd) {
    $this->freezeSecond();
    [$from, $kind, $to] = $fromTheOtherEnd ? [$this->b, $type->inverse(), $this->a] : [$this->a, $type, $this->b];
    [$onA, $onB] = ["{$type->label()} CTLN-1", "{$type->inverse()->label()} HUB-1"];
    $newest = fn (Issue $issue): IssueChange => $issue->fieldChanges()->reorder('id', 'desc')->firstOrFail();

    foreach (['link', 'unlink'] as $step) {
        $this->travel(1)->hours();
        $step === 'link'
            ? app(LinkIssues::class)->handle($actor, $from, $kind, $to)
            : app(UnlinkIssues::class)->handle($actor, $from, $kind, $to);

        foreach ([$this->a, $this->b] as $issue) {
            expect($newest($issue)->actor->is($actor))->toBeTrue()
                ->and($newest($issue)->created_at->equalTo(now()))->toBeTrue()
                ->and($issue->fresh()->updated_at->equalTo(now()))->toBeTrue();
        }
    }

    expect(keptLinks($this->a))->toBe([[null, $onA], [$onA, null]])
        ->and(keptLinks($this->b))->toBe([[null, $onB], [$onB, null]]);
})->with('link types')->with([
    'a person' => [fn (): Actor => User::factory()->create()],
    'a program' => [fn (): Actor => Program::factory()->create()],
])->with(['from the same end' => false, 'from the other end' => true]);

test('each type can be removed from either end, and is then gone from both', function (IssueLinkType $type, bool $fromTheOtherEnd) {
    ($this->link)($this->a, $type, $this->b);

    $removed = $fromTheOtherEnd
        ? ($this->unlink)($this->b, $type->inverse(), $this->a)
        : ($this->unlink)($this->a, $type, $this->b);

    expect($removed)->toBeTrue()
        ->and(linkedAs($this->a, $type))->toBe([])
        ->and(linkedAs($this->b, $type->inverse()))->toBe([])
        ->and(IssueLink::query()->count())->toBe(0);
})->with('link types')->with(['from the same end' => false, 'from the other end' => true]);

test("an issue can't be linked to itself", function (IssueLinkType $type) {
    expect(refusal(fn () => ($this->link)($this->a, $type, $this->a)))
        ->toBe(['link' => ["An issue can't be linked to itself."]])
        ->and(IssueLink::query()->count())->toBe(0)
        ->and($this->a->fresh()->status)->toBe(IssueStatus::Triage);
})->with('link types');

test('the same link again, from either end, adds no row and touches neither issue', function (IssueLinkType $type) {
    ($this->link)($this->a, $type, $this->b);
    $touched = [$this->a->fresh()->updated_at, $this->b->fresh()->updated_at];

    $this->travel(1)->minute();

    expect(($this->link)($this->a, $type, $this->b)->wasRecentlyCreated)->toBeFalse()
        ->and(($this->link)($this->b, $type->inverse(), $this->a)->wasRecentlyCreated)->toBeFalse()
        ->and(IssueLink::query()->count())->toBe(1)
        ->and($this->a->fresh()->updated_at->equalTo($touched[0]))->toBeTrue()
        ->and($this->b->fresh()->updated_at->equalTo($touched[1]))->toBeTrue();
})->with('link types');

test('the database refuses a repeated row, and a second original for one issue', function () {
    $c = ($this->make)();
    $row = fn (Issue $from, string $type, Issue $to) => DB::table('issue_links')->insert([
        'issue_id' => $from->id,
        'related_issue_id' => $to->id,
        'type' => $type,
        'actor_type' => 'user',
        'actor_id' => $this->person->id,
    ]);

    $row($this->a, 'blocks', $this->b);
    $row($this->a, 'duplicate_of', $this->b);
    $row($this->a, 'blocks', $c);

    expect(fn () => DB::transaction(fn () => $row($this->a, 'blocks', $this->b)))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => $row($this->a, 'duplicate_of', $c)))->toThrow(QueryException::class)
        ->and(IssueLink::query()->count())->toBe(3);
});

test('two issues can be related and blocking, and removing one leaves the other', function () {
    ($this->link)($this->a, IssueLinkType::Related, $this->b);
    ($this->link)($this->a, IssueLinkType::Blocks, $this->b);

    ($this->unlink)($this->a, IssueLinkType::Blocks, $this->b);

    expect(storedLinks())->toBe([[$this->a->id, 'related', $this->b->id]]);
});

test('related links show from both ends whichever way they were added, oldest first', function () {
    $c = ($this->make)();

    ($this->link)($c, IssueLinkType::Related, $this->a);
    ($this->link)($this->a, IssueLinkType::Related, $this->b);

    expect(linkedAs($this->a, IssueLinkType::Related))->toBe(['HUB-2', 'CTLN-1']);
});

test('adding and removing touch both issues, and removing a missing link touches neither', function () {
    $made = $this->a->fresh()->updated_at;

    $this->travel(1)->minute();
    expect(($this->unlink)($this->a, IssueLinkType::Blocks, $this->b))->toBeFalse()
        ->and($this->a->fresh()->updated_at->equalTo($made))->toBeTrue()
        ->and($this->b->fresh()->updated_at->equalTo($this->b->created_at))->toBeTrue();

    ($this->link)($this->a, IssueLinkType::Blocks, $this->b);
    $linked = [$this->a->fresh()->updated_at, $this->b->fresh()->updated_at];

    expect($linked[0]->greaterThan($made))->toBeTrue()
        ->and($linked[1]->greaterThan($made))->toBeTrue();

    $this->travel(1)->minute();
    ($this->unlink)($this->a, IssueLinkType::Blocks, $this->b);

    expect($this->a->fresh()->updated_at->greaterThan($linked[0]))->toBeTrue()
        ->and($this->b->fresh()->updated_at->greaterThan($linked[1]))->toBeTrue();
});

test("a program's link keeps the program as its actor", function () {
    $program = Program::factory()->create();

    app(LinkIssues::class)->handle($program, $this->a, IssueLinkType::Related, $this->b);

    expect(IssueLink::query()->sole()->actor->is($program))->toBeTrue();
});

test('a link to a finished issue works and leaves its status alone', function () {
    $done = ($this->make)(status: IssueStatus::Done);

    ($this->link)($this->a, IssueLinkType::Related, $done);

    expect(linkedAs($done, IssueLinkType::Related))->toBe(['HUB-1'])
        ->and($done->fresh()->status)->toBe(IssueStatus::Done)
        ->and($done->statusChanges()->count())->toBe(1);
});

describe('blocks loops', function () {
    test('two issues cannot block each other', function () {
        ($this->link)($this->a, IssueLinkType::Blocks, $this->b);

        expect(refusal(fn () => ($this->link)($this->b, IssueLinkType::Blocks, $this->a)))
            ->toBe(['link' => ["HUB-1 already blocks CTLN-1, directly or through other issues, so CTLN-1 can't block it."]])
            ->and(refusal(fn () => ($this->link)($this->a, IssueLinkType::BlockedBy, $this->b)))->toHaveKey('link')
            ->and(IssueLink::query()->count())->toBe(1);
    });

    test('a longer loop is refused too', function () {
        $c = ($this->make)();

        ($this->link)($this->a, IssueLinkType::Blocks, $this->b);
        ($this->link)($this->b, IssueLinkType::Blocks, $c);

        expect(refusal(fn () => ($this->link)($c, IssueLinkType::Blocks, $this->a)))
            ->toBe(['link' => ["HUB-1 already blocks HUB-2, directly or through other issues, so HUB-2 can't block it."]])
            ->and(IssueLink::query()->count())->toBe(2);
    });
});

describe('duplicates', function () {
    test('linking moves the duplicate to Duplicate, with one change by the actor', function (bool $fromTheOriginalsEnd) {
        $program = Program::factory()->create();

        $fromTheOriginalsEnd
            ? app(LinkIssues::class)->handle($program, $this->b, IssueLinkType::DuplicatedBy, $this->a)
            : app(LinkIssues::class)->handle($program, $this->a, IssueLinkType::DuplicateOf, $this->b);

        $change = $this->a->statusChanges()->reorder('id', 'desc')->first();

        expect(storedLinks())->toBe([[$this->a->id, 'duplicate_of', $this->b->id]])
            ->and($this->a->fresh()->status)->toBe(IssueStatus::Duplicate)
            ->and($this->a->statusChanges()->count())->toBe(2)
            ->and($change->actor->is($program))->toBeTrue()
            ->and($this->b->fresh()->status)->toBe(IssueStatus::Triage)
            ->and($this->b->statusChanges()->count())->toBe(1);
    })->with(['from the duplicate' => false, 'from the original' => true]);

    test('a second original replaces the first, records no status change and touches the old one', function () {
        $c = ($this->make)();
        ($this->link)($this->a, IssueLinkType::DuplicateOf, $this->b);
        $touched = $this->b->fresh()->updated_at;

        $this->travel(1)->minute();
        ($this->link)($this->a, IssueLinkType::DuplicateOf, $c);

        expect(storedLinks())->toBe([[$this->a->id, 'duplicate_of', $c->id]])
            ->and($this->a->statusChanges()->count())->toBe(2)
            ->and($this->a->fresh()->status)->toBe(IssueStatus::Duplicate)
            ->and($this->b->fresh()->updated_at->greaterThan($touched))->toBeTrue();
    });

    test('a loop is refused, leaving statuses and links as they were', function () {
        $c = ($this->make)();
        ($this->link)($this->a, IssueLinkType::DuplicateOf, $this->b);
        ($this->link)($this->b, IssueLinkType::DuplicateOf, $c);
        $links = storedLinks();

        expect(refusal(fn () => ($this->link)($c, IssueLinkType::DuplicateOf, $this->a)))
            ->toBe(['link' => ["HUB-1 is already a duplicate of HUB-2, directly or through other issues, so HUB-2 can't be a duplicate of it."]])
            ->and(storedLinks())->toBe($links)
            ->and($c->fresh()->status)->toBe(IssueStatus::Triage);
    });

    test('replacing an original is kept as a removal and then an addition, on each issue it touches', function () {
        $program = Program::factory()->create();
        $c = ($this->make)();
        ($this->link)($this->a, IssueLinkType::DuplicateOf, $this->b);
        IssueChange::query()->delete();
        $this->travel(1)->hours();

        app(LinkIssues::class)->handle($program, $this->a, IssueLinkType::DuplicateOf, $c);

        expect(keptLinks($this->a))->toBe([['Duplicate of CTLN-1', null], [null, 'Duplicate of HUB-2']])
            ->and(keptLinks($this->b))->toBe([['Duplicated by HUB-1', null]])
            ->and(keptLinks($c))->toBe([[null, 'Duplicated by HUB-1']])
            ->and(IssueChange::query()->get()->every(fn (IssueChange $change): bool => $change->actor->is($program)))->toBeTrue();
    });

    test('moving out of Duplicate keeps the removed link on both issues, at the time of the move', function () {
        $this->freezeSecond();
        $program = Program::factory()->create();
        ($this->link)($this->a, IssueLinkType::DuplicateOf, $this->b);
        IssueChange::query()->delete();
        $this->travel(1)->hours();

        app(ChangeIssueStatus::class)->handle($program, $this->a, IssueStatus::Todo);

        expect(keptLinks($this->a))->toBe([['Duplicate of CTLN-1', null]])
            ->and(keptLinks($this->b))->toBe([['Duplicated by HUB-1', null]])
            ->and(IssueChange::query()->get()->every(
                fn (IssueChange $change): bool => $change->actor->is($program) && $change->created_at->equalTo(now()),
            ))->toBeTrue();
    });

    test('a repeat, a missing link and a refusal keep nothing, and a refused replacement leaves the original', function () {
        ($this->link)($this->a, IssueLinkType::DuplicateOf, $this->b);
        $c = ($this->make)();
        ($this->link)($c, IssueLinkType::DuplicateOf, $this->a);
        $links = storedLinks();
        $kept = IssueChange::query()->count();

        ($this->link)($this->b, IssueLinkType::DuplicatedBy, $this->a);
        ($this->unlink)($this->a, IssueLinkType::Blocks, $this->b);

        expect(refusal(fn () => ($this->link)($this->a, IssueLinkType::Related, $this->a)))->toHaveKey('link')
            ->and(refusal(fn () => ($this->link)($this->a, IssueLinkType::DuplicateOf, $c)))->toHaveKey('link')
            ->and(storedLinks())->toBe($links)
            ->and(IssueChange::query()->count())->toBe($kept);
    });

    test('replacing an original from a page needs the issue to be in Duplicate still, whatever the model says', function () {
        $c = ($this->make)();
        ($this->link)($this->a, IssueLinkType::DuplicateOf, $this->b);
        $shown = $this->a->fresh();

        $repeat = app(ReplaceOriginal::class)->handle($this->person, $shown, $this->b);
        $link = app(ReplaceOriginal::class)->handle($this->person, $shown, $c);
        expect([$repeat->wasRecentlyCreated, $link->wasRecentlyCreated])->toBe([false, true])
            ->and(storedLinks())->toBe([[$this->a->id, 'duplicate_of', $c->id]]);

        app(ChangeIssueStatus::class)->handle($this->person, $this->a, IssueStatus::Done);
        $kept = IssueChange::query()->count();

        expect($shown->status)->toBe(IssueStatus::Duplicate)
            ->and(refusal(fn () => app(ReplaceOriginal::class)->handle($this->person, $shown, $this->b)))
            ->toBe(['status' => ["HUB-1 is already in Done, so it wasn't moved."]])
            ->and($this->a->fresh()->status)->toBe(IssueStatus::Done)
            ->and(storedLinks())->toBe([])
            ->and(IssueChange::query()->count())->toBe($kept);
    });

    // A test has one connection, so nothing can wait on a lock: this shows only that the rows are locked in one query,
    // before any change.
    test('the current original is locked together with the other issues', function (Closure $change, array $names) {
        $c = ($this->make)();
        ($this->link)($c, IssueLinkType::DuplicateOf, $this->b);
        $ids = ['a' => $this->a->id, 'b' => $this->b->id, 'c' => $c->id];

        $reads = issuesReadTogetherFirst(fn () => $change->call($this, $c));

        expect($reads[0])->toBe(array_values(array_intersect_key($ids, array_flip($names))));
    })->with([
        'replacing it' => [function (Issue $c) {
            app(LinkIssues::class)->handle($this->person, $c, IssueLinkType::DuplicateOf, $this->a);
        }, ['a', 'b', 'c']],
        'replacing it from the other end' => [function (Issue $c) {
            app(LinkIssues::class)->handle($this->person, $this->a, IssueLinkType::DuplicatedBy, $c);
        }, ['a', 'b', 'c']],
        'replacing it from a page' => [function (Issue $c) {
            app(ReplaceOriginal::class)->handle($this->person, $c, $this->a);
        }, ['a', 'b', 'c']],
        'moving out of Duplicate' => [function (Issue $c) {
            app(ChangeIssueStatus::class)->handle($this->person, $c, IssueStatus::Todo);
        }, ['b', 'c']],
        'moving out of Duplicate from a page' => [function (Issue $c) {
            app(MoveIssue::class)->handle($this->person, $c, IssueStatus::Duplicate, IssueStatus::Todo);
        }, ['b', 'c']],
    ]);

    test('a chain is allowed', function () {
        $c = ($this->make)();

        ($this->link)($this->a, IssueLinkType::DuplicateOf, $this->b);
        ($this->link)($this->b, IssueLinkType::DuplicateOf, $c);

        expect(IssueLink::query()->count())->toBe(2)
            ->and($this->b->fresh()->status)->toBe(IssueStatus::Duplicate);
    });

    test('an issue cannot be moved to Duplicate without an original', function () {
        expect(refusal(fn () => app(ChangeIssueStatus::class)->handle($this->person, $this->a, IssueStatus::Duplicate)))
            ->toBe(['status' => ["Say which issue it's a duplicate of."]])
            ->and($this->a->fresh()->status)->toBe(IssueStatus::Triage)
            ->and($this->a->statusChanges()->count())->toBe(1);
    });

    test('an issue cannot be made in Duplicate, and takes no number', function () {
        expect(refusal(fn () => ($this->make)(status: IssueStatus::Duplicate)))
            ->toBe(['status' => ["Say which issue it's a duplicate of."]])
            ->and(Issue::query()->count())->toBe(2)
            ->and($this->project->fresh()->last_issue_number)->toBe(1);
    });

    test('moving out of Duplicate removes that link only, and touches the original', function () {
        ($this->link)($this->a, IssueLinkType::Related, $this->b);
        ($this->link)($this->a, IssueLinkType::DuplicateOf, $this->b);
        $touched = $this->b->fresh()->updated_at;

        $this->travel(1)->minute();
        app(ChangeIssueStatus::class)->handle($this->person, $this->a, IssueStatus::Todo);

        expect(storedLinks())->toBe([[$this->a->id, 'related', $this->b->id]])
            ->and($this->a->fresh()->status)->toBe(IssueStatus::Todo)
            ->and($this->b->fresh()->updated_at->greaterThan($touched))->toBeTrue();
    });

    test('removing the link puts the earlier status back, with the actor', function (IssueStatus $earlier) {
        $program = Program::factory()->create();
        $issue = ($this->make)(status: $earlier);
        ($this->link)($issue, IssueLinkType::DuplicateOf, $this->b);

        app(UnlinkIssues::class)->handle($program, $issue, IssueLinkType::DuplicateOf, $this->b);

        $change = $issue->statusChanges()->reorder('id', 'desc')->first();

        expect($issue->status)->toBe($earlier)
            ->and($change->from_status)->toBe(IssueStatus::Duplicate)
            ->and($change->actor->is($program))->toBeTrue()
            ->and(IssueLink::query()->count())->toBe(0);
    })->with([IssueStatus::Backlog, IssueStatus::InProgress, IssueStatus::Done]);

    test('removing the link from an issue with no history gives Triage', function () {
        $migrated = Issue::factory()->inProject($this->project)->withStatus(IssueStatus::Duplicate)->create();
        $link = new IssueLink(['issue_id' => $migrated->id, 'related_issue_id' => $this->b->id, 'type' => IssueLinkType::DuplicateOf]);
        $link->setActor($this->person)->save();

        ($this->unlink)($migrated, IssueLinkType::DuplicateOf, $this->b);

        expect($migrated->fresh()->status)->toBe(IssueStatus::Triage);
    });
});

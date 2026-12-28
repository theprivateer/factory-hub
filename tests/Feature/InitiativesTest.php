<?php

use App\Actions\Initiatives\ChangeInitiativeStatus;
use App\Actions\Initiatives\CreateInitiative;
use App\Actions\Initiatives\UpdateInitiative;
use App\Enums\InitiativeStatus;
use App\Enums\IssueStatus;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->project = Project::factory()->create(['key' => 'HUB']);
});

test('an initiative is made with any of its statuses', function (InitiativeStatus $status) {
    $initiative = app(CreateInitiative::class)->handle($this->project, 'Search', 'Find anything.', $status, 'A **long** description.');

    $this->assertDatabaseHas('initiatives', [
        'project_id' => $this->project->id,
        'name' => 'Search',
        'summary' => 'Find anything.',
        'status' => $status->value,
        'description' => 'A **long** description.',
    ]);
    expect($initiative->fresh()->status)->toBe($status)
        ->and($initiative->project->is($this->project))->toBeTrue()
        ->and($this->project->initiatives()->pluck('id')->all())->toBe([$initiative->id]);
})->with(InitiativeStatus::cases());

test('an initiative starts in the backlog', function () {
    $initiative = app(CreateInitiative::class)->handle($this->project, 'Search');

    expect($initiative->fresh())
        ->status->toBe(InitiativeStatus::Backlog)
        ->summary->toBeNull()
        ->description->toBeNull();
});

test('a name is required, and trimmed', function () {
    expect(refusal(fn () => app(CreateInitiative::class)->handle($this->project, '   ')))->toHaveKey('name')
        ->and(app(CreateInitiative::class)->handle($this->project, '  Search  ')->name)->toBe('Search');
});

test('a name is unique in its project, ignoring case, but can be used in another', function () {
    app(CreateInitiative::class)->handle($this->project, 'Search');

    expect(refusal(fn () => app(CreateInitiative::class)->handle($this->project, 'SEARCH')))
        ->toBe(['name' => ['HUB already has an initiative called SEARCH.']]);

    app(CreateInitiative::class)->handle(Project::factory()->create(), 'Search');

    expect(Initiative::query()->count())->toBe(2);
});

test('the database refuses a name that differs only in case in the same project', function () {
    Initiative::factory()->inProject($this->project)->create(['name' => 'Search']);

    expect(fn () => Initiative::factory()->inProject($this->project)->create(['name' => 'search']))
        ->toThrow(QueryException::class);
});

test('a summary is trimmed, and an empty one is null', function () {
    expect(app(CreateInitiative::class)->handle($this->project, 'One', '  Find anything.  ')->summary)->toBe('Find anything.')
        ->and(app(CreateInitiative::class)->handle($this->project, 'Two', '   ')->summary)->toBeNull();
});

test('a summary is one line of up to 255 characters', function (string $summary) {
    expect(refusal(fn () => app(CreateInitiative::class)->handle($this->project, 'Search', $summary)))->toHaveKey('summary');
    expect(Initiative::query()->count())->toBe(0);
})->with([
    'too long' => str_repeat('a', 256),
    'a line break' => "First line\nsecond line",
    'a carriage return' => "First line\rsecond line",
]);

test('updating changes each text and leaves the status, and an initiative keeps its own name', function () {
    $initiative = app(CreateInitiative::class)->handle($this->project, 'Search', 'Find anything.', InitiativeStatus::Planned);

    app(UpdateInitiative::class)->handle($initiative, $initiative->textFingerprint(), 'search', 'Find everything.', 'Now with **filters**.');

    expect($initiative->fresh())
        ->name->toBe('search')
        ->summary->toBe('Find everything.')
        ->status->toBe(InitiativeStatus::Planned)
        ->description->toBe('Now with **filters**.');

    app(UpdateInitiative::class)->handle($initiative, $initiative->textFingerprint(), 'search', null, '');

    expect($initiative->fresh())
        ->summary->toBeNull()
        ->description->toBeNull()
        ->status->toBe(InitiativeStatus::Planned);
});

test("updating can't take another initiative's name in the project, or a summary with a line break", function () {
    app(CreateInitiative::class)->handle($this->project, 'Search');
    $other = app(CreateInitiative::class)->handle($this->project, 'Labels');

    expect(refusal(fn () => app(UpdateInitiative::class)->handle($other, $other->textFingerprint(), ' search ', null, null)))
        ->toHaveKey('name')
        ->and(refusal(fn () => app(UpdateInitiative::class)->handle($other, $other->textFingerprint(), 'Labels', "One\nTwo", null)))
        ->toHaveKey('summary')
        ->and($other->fresh()->name)->toBe('Labels');
});

describe('an out-of-date update', function () {
    beforeEach(function () {
        $this->initiative = app(CreateInitiative::class)->handle($this->project, 'Search', 'Find anything.', InitiativeStatus::Backlog, 'Mine.');
        $this->opened = $this->initiative->textFingerprint();
        $this->update = fn (string $fingerprint, string $name, ?string $summary, ?string $description) => app(UpdateInitiative::class)
            ->handle(Initiative::query()->findOrFail($this->initiative->id), $fingerprint, $name, $summary, $description);
    });

    test('it is refused and saves nothing, whichever text changed', function (array $theirs) {
        ($this->update)($this->opened, ...$theirs);

        expect(refusal(fn () => ($this->update)($this->opened, 'Search', 'Find anything.', 'Mine again.')))
            ->toBe(['initiative' => ['The initiative has changed since you opened it.']])
            ->and(array_values($this->initiative->fresh()->only(['name', 'summary', 'description'])))->toBe($theirs);
    })->with([
        'the name' => [['Finding', 'Find anything.', 'Mine.']],
        'the summary' => [['Search', null, 'Mine.']],
        'the description' => [['Search', 'Find anything.', 'Theirs.']],
    ]);

    test('the same texts as those saved succeed and change nothing', function () {
        $this->travel(-1)->hours();
        ($this->update)($this->opened, 'Finding', null, "Theirs.\nTwo lines.");
        $this->travelBack();
        $before = $this->initiative->fresh()->getAttributes();

        expect(($this->update)($this->opened, ' Finding ', ' ', "Theirs.\r\nTwo lines.\n")->name)->toBe('Finding')
            ->and($this->initiative->fresh()->getAttributes())->toBe($before);
    });

    // A test has one connection, which its own lock doesn't stop, so this makes the other edit after the checks that
    // come before the lock.
    test('what is compared is read under the lock, not before it', function () {
        $edited = false;
        DB::listen(function (QueryExecuted $query) use (&$edited): void {
            if (! $edited && str_contains($query->sql, 'lower(name)')) {
                $edited = true;
                Initiative::query()->whereKey($this->initiative->id)->update(['description' => 'Theirs.']);
            }
        });

        expect(refusal(fn () => ($this->update)($this->opened, 'Search', 'Find anything.', 'Mine again.')))->toHaveKey('initiative')
            ->and($edited)->toBeTrue()
            ->and($this->initiative->fresh()->description)->toBe('Theirs.');
    });

    test("a status changed since doesn't refuse it, and isn't undone", function () {
        $stale = Initiative::query()->findOrFail($this->initiative->id);
        app(ChangeInitiativeStatus::class)->handle($this->initiative, InitiativeStatus::Completed);

        app(UpdateInitiative::class)->handle($stale, $this->opened, 'Finding', null, null);

        expect($this->initiative->fresh())->name->toBe('Finding')->status->toBe(InitiativeStatus::Completed);
    });
});

test('changing the status changes nothing else, even from a model with old texts', function () {
    $initiative = app(CreateInitiative::class)->handle($this->project, 'Search', 'Find anything.', description: 'Old.');
    $stale = Initiative::query()->findOrFail($initiative->id);
    $stale->name = 'Not saved';
    app(UpdateInitiative::class)->handle($initiative, $initiative->textFingerprint(), 'Finding', null, 'New.');

    app(ChangeInitiativeStatus::class)->handle($stale, InitiativeStatus::InProgress);

    expect($initiative->fresh()->only(['name', 'summary', 'status', 'description']))->toBe([
        'name' => 'Finding', 'summary' => null, 'status' => InitiativeStatus::InProgress, 'description' => 'New.',
    ])->and($stale->name)->toBe('Finding');
});

/**
 * Tests have one connection, so the other request's initiative is put in just after the name is checked, before this one's
 * transaction starts.
 */
test('a name taken between the check and the save is refused as any other', function (Closure $save) {
    $initiative = app(CreateInitiative::class)->handle($this->project, 'Labels');
    $taken = false;
    DB::listen(function (QueryExecuted $query) use (&$taken): void {
        if (! $taken && str_contains($query->sql, 'lower(name)')) {
            $taken = true;
            Initiative::factory()->inProject($this->project)->create(['name' => 'Search']);
        }
    });

    expect(refusal(fn () => $save($this->project, $initiative)))->toBe(['name' => ['HUB already has an initiative called search.']])
        ->and($taken)->toBeTrue()
        ->and(Initiative::query()->orderBy('id')->pluck('name')->all())->toBe(['Labels', 'Search']);
})->with([
    'creating' => [fn (Project $project) => app(CreateInitiative::class)->handle($project, 'search')],
    'updating' => [fn (Project $project, Initiative $initiative) => app(UpdateInitiative::class)
        ->handle($initiative, $initiative->textFingerprint(), 'search', null, null)],
]);

test('null bytes go and line endings are tidied, creating and updating', function () {
    $initiative = app(CreateInitiative::class)->handle($this->project, "Sea\0rch", "Find\0 it.", description: "One\r\ntwo\0\rthree\n");
    $texts = fn (): array => array_values($initiative->fresh()->only(['name', 'summary', 'description']));

    expect($texts())->toBe(['Search', 'Find it.', "One\ntwo\nthree"]);

    app(UpdateInitiative::class)->handle($initiative, $initiative->textFingerprint(), "\0Find", "\0", "\r\nFour\r\nfive\0");

    expect($texts())->toBe(['Find', null, "Four\nfive"]);
});

describe('progress', function () {
    beforeEach(function () {
        $this->initiative = Initiative::factory()->inProject($this->project)->create();
        $this->reporter = User::factory()->create();
        $this->add = fn (IssueStatus $status, int $count = 1) => Issue::factory()->count($count)->inProject($this->project)->by($this->reporter)
            ->withStatus($status)->create(['initiative_id' => $this->initiative->id, 'reporter_id' => $this->reporter->id]);
        // Counted each way a page can: with the list's query, and on its own.
        $this->progress = function (): ?int {
            $listed = Initiative::query()->withCount(Initiative::progressCounts())->findOrFail($this->initiative->id)->progress();
            expect($this->initiative->fresh()->progress())->toBe($listed);

            return $listed;
        };
    });

    test('each status alone', function (IssueStatus $status, ?int $progress) {
        ($this->add)($status);
        Issue::factory()->inProject($this->project)->withStatus(IssueStatus::Done)->create();

        expect(($this->progress)())->toBe($progress);
    })->with([
        [IssueStatus::Triage, 0], [IssueStatus::Backlog, 0], [IssueStatus::Todo, 0], [IssueStatus::InProgress, 0], [IssueStatus::InReview, 0],
        [IssueStatus::Done, 100], [IssueStatus::Canceled, null], [IssueStatus::Duplicate, null],
    ]);

    test('with no issues, or none that count, there is no percentage', function () {
        expect(($this->progress)())->toBeNull();

        ($this->add)(IssueStatus::Canceled, 2);
        ($this->add)(IssueStatus::Duplicate);

        expect(($this->progress)())->toBeNull();
    });

    test('Canceled and Duplicate are left out of a mixture', function () {
        ($this->add)(IssueStatus::Done, 2);
        ($this->add)(IssueStatus::Todo);
        ($this->add)(IssueStatus::Canceled);
        ($this->add)(IssueStatus::Duplicate);

        expect(($this->progress)())->toBe(66);
    });

    test('it is rounded down, but is at least 1 once any is done', function (int $done, int $counted, int $progress) {
        $initiative = Initiative::factory()->make();
        $initiative->setAttribute('done_issues_count', $done)->setAttribute('counted_issues_count', $counted);

        expect($initiative->progress())->toBe($progress);
    })->with([[0, 300, 0], [1, 300, 1], [249, 250, 99], [250, 250, 100]]);
});

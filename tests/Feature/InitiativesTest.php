<?php

use App\Actions\Initiatives\ChangeInitiativeStatus;
use App\Actions\Initiatives\CreateInitiative;
use App\Actions\Initiatives\ListInitiativeChanges;
use App\Actions\Initiatives\UpdateInitiative;
use App\Contracts\Actor;
use App\Enums\InitiativeField;
use App\Enums\InitiativeStatus;
use App\Enums\IssueStatus;
use App\Models\DescriptionVersion;
use App\Models\Initiative;
use App\Models\InitiativeChange;
use App\Models\Issue;
use App\Models\Program;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->project = Project::factory()->create(['key' => 'HUB']);
    $this->person = User::factory()->create(['name' => 'Ada Member']);
});

/**
 * An initiative's kept changes, oldest first, as the field, the old value and the new one.
 *
 * @return list<array{InitiativeField, string|null, string|null}>
 */
function keptInitiativeChanges(Initiative $initiative): array
{
    return $initiative->fieldChanges()->get()
        ->map(fn (InitiativeChange $change): array => [$change->field, $change->old_value, $change->new_value])
        ->all();
}

test('an initiative is made with any of its statuses', function (InitiativeStatus $status) {
    $initiative = app(CreateInitiative::class)->handle($this->person, $this->project, 'Search', 'Find anything.', $status, 'A **long** description.');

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
    $initiative = app(CreateInitiative::class)->handle($this->person, $this->project, 'Search');

    expect($initiative->fresh())
        ->status->toBe(InitiativeStatus::Backlog)
        ->summary->toBeNull()
        ->description->toBeNull();
});

test('an initiative is made now, or when it is said to have been, in UTC', function () {
    $this->travelTo('2026-01-15 10:00:00');
    $create = app(CreateInitiative::class);

    $new = $create->handle($this->person, $this->project, 'Search')->fresh();
    $old = $create->handle($this->person, $this->project, 'Labels', createdAt: CarbonImmutable::parse('2025-03-04T05:06:07.890+10:00'))->fresh();

    expect($new->created_at->toDateTimeString())->toBe('2026-01-15 10:00:00')
        ->and($old->created_at->toDateTimeString())->toBe('2025-03-03 19:06:07')
        ->and($old->updated_at->toDateTimeString())->toBe('2026-01-15 10:00:00')
        ->and($old->descriptionVersions()->sole()->created_at->toDateTimeString())->toBe('2026-01-15 10:00:00');
});

test('a name is required, and trimmed', function () {
    expect(refusal(fn () => app(CreateInitiative::class)->handle($this->person, $this->project, '   ')))->toHaveKey('name')
        ->and(app(CreateInitiative::class)->handle($this->person, $this->project, '  Search  ')->name)->toBe('Search');
});

test('a name is unique in its project, ignoring case, but can be used in another', function () {
    app(CreateInitiative::class)->handle($this->person, $this->project, 'Search');

    expect(refusal(fn () => app(CreateInitiative::class)->handle($this->person, $this->project, 'SEARCH')))
        ->toBe(['name' => ['HUB already has an initiative called SEARCH.']]);

    app(CreateInitiative::class)->handle($this->person, Project::factory()->create(), 'Search');

    expect(Initiative::query()->count())->toBe(2);
});

test('the database refuses a name that differs only in case in the same project', function () {
    Initiative::factory()->inProject($this->project)->create(['name' => 'Search']);

    expect(fn () => Initiative::factory()->inProject($this->project)->create(['name' => 'search']))
        ->toThrow(QueryException::class);
});

test('a summary is trimmed, and an empty one is null', function () {
    expect(app(CreateInitiative::class)->handle($this->person, $this->project, 'One', '  Find anything.  ')->summary)->toBe('Find anything.')
        ->and(app(CreateInitiative::class)->handle($this->person, $this->project, 'Two', '   ')->summary)->toBeNull();
});

test('a summary is one line of up to 255 characters', function (string $summary) {
    expect(refusal(fn () => app(CreateInitiative::class)->handle($this->person, $this->project, 'Search', $summary)))->toHaveKey('summary');
    expect(Initiative::query()->count())->toBe(0);
})->with([
    'too long' => str_repeat('a', 256),
    'a line break' => "First line\nsecond line",
    'a carriage return' => "First line\rsecond line",
]);

test('updating changes each text and leaves the status, and an initiative keeps its own name', function () {
    $initiative = app(CreateInitiative::class)->handle($this->person, $this->project, 'Search', 'Find anything.', InitiativeStatus::Planned);

    app(UpdateInitiative::class)->handle($this->person, $initiative, $initiative->textFingerprint(), 'search', 'Find everything.', 'Now with **filters**.');

    expect($initiative->fresh())
        ->name->toBe('search')
        ->summary->toBe('Find everything.')
        ->status->toBe(InitiativeStatus::Planned)
        ->description->toBe('Now with **filters**.');

    app(UpdateInitiative::class)->handle($this->person, $initiative, $initiative->textFingerprint(), 'search', null, '');

    expect($initiative->fresh())
        ->summary->toBeNull()
        ->description->toBeNull()
        ->status->toBe(InitiativeStatus::Planned);
});

test("updating can't take another initiative's name in the project, or a summary with a line break", function () {
    app(CreateInitiative::class)->handle($this->person, $this->project, 'Search');
    $other = app(CreateInitiative::class)->handle($this->person, $this->project, 'Labels');

    expect(refusal(fn () => app(UpdateInitiative::class)->handle($this->person, $other, $other->textFingerprint(), ' search ', null, null)))
        ->toHaveKey('name')
        ->and(refusal(fn () => app(UpdateInitiative::class)->handle($this->person, $other, $other->textFingerprint(), 'Labels', "One\nTwo", null)))
        ->toHaveKey('summary')
        ->and($other->fresh()->name)->toBe('Labels');
});

describe('an out-of-date update', function () {
    beforeEach(function () {
        $this->initiative = app(CreateInitiative::class)->handle($this->person, $this->project, 'Search', 'Find anything.', InitiativeStatus::Backlog, 'Mine.');
        $this->opened = $this->initiative->textFingerprint();
        $this->update = fn (string $fingerprint, string $name, ?string $summary, ?string $description) => app(UpdateInitiative::class)
            ->handle($this->person, Initiative::query()->findOrFail($this->initiative->id), $fingerprint, $name, $summary, $description);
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
        app(ChangeInitiativeStatus::class)->handle($this->person, $this->initiative, InitiativeStatus::Completed);

        app(UpdateInitiative::class)->handle($this->person, $stale, $this->opened, 'Finding', null, null);

        expect($this->initiative->fresh())->name->toBe('Finding')->status->toBe(InitiativeStatus::Completed);
    });
});

test('changing the status changes nothing else, even from a model with old texts', function () {
    $initiative = app(CreateInitiative::class)->handle($this->person, $this->project, 'Search', 'Find anything.', description: 'Old.');
    $stale = Initiative::query()->findOrFail($initiative->id);
    $stale->name = 'Not saved';
    app(UpdateInitiative::class)->handle($this->person, $initiative, $initiative->textFingerprint(), 'Finding', null, 'New.');

    app(ChangeInitiativeStatus::class)->handle($this->person, $stale, InitiativeStatus::InProgress);

    expect($initiative->fresh()->only(['name', 'summary', 'status', 'description']))->toBe([
        'name' => 'Finding', 'summary' => null, 'status' => InitiativeStatus::InProgress, 'description' => 'New.',
    ])->and($stale->name)->toBe('Finding');
});

/**
 * Tests have one connection, so the other request's initiative is put in just after the name is checked, before this one's
 * transaction starts.
 */
test('a name taken between the check and the save is refused as any other', function (Closure $save) {
    $initiative = app(CreateInitiative::class)->handle($this->person, $this->project, 'Labels');
    $taken = false;
    DB::listen(function (QueryExecuted $query) use (&$taken): void {
        if (! $taken && str_contains($query->sql, 'lower(name)')) {
            $taken = true;
            Initiative::factory()->inProject($this->project)->create(['name' => 'Search']);
        }
    });

    expect(refusal(fn () => $save($this->person, $this->project, $initiative)))->toBe(['name' => ['HUB already has an initiative called search.']])
        ->and($taken)->toBeTrue()
        ->and(keptInitiativeChanges($initiative))->toBe([])
        ->and(DescriptionVersion::query()->count())->toBe(1)
        ->and(Initiative::query()->orderBy('id')->pluck('name')->all())->toBe(['Labels', 'Search']);
})->with([
    'creating' => [fn (User $person, Project $project) => app(CreateInitiative::class)->handle($person, $project, 'search', description: 'New.')],
    'updating' => [fn (User $person, Project $project, Initiative $initiative) => app(UpdateInitiative::class)
        ->handle($person, $initiative, $initiative->textFingerprint(), 'search', 'New.', 'New.')],
]);

test('null bytes go and line endings are tidied, creating and updating', function () {
    $initiative = app(CreateInitiative::class)->handle($this->person, $this->project, "Sea\0rch", "Find\0 it.", description: "One\r\ntwo\0\rthree\n");
    $texts = fn (): array => array_values($initiative->fresh()->only(['name', 'summary', 'description']));

    expect($texts())->toBe(['Search', 'Find it.', "One\ntwo\nthree"]);

    app(UpdateInitiative::class)->handle($this->person, $initiative, $initiative->textFingerprint(), "\0Find", "\0", "\r\nFour\r\nfive\0");

    expect($texts())->toBe(['Find', null, "Four\nfive"]);
});

describe('who made it and each change', function () {
    beforeEach(function () {
        $this->initiative = app(CreateInitiative::class)->handle($this->person, $this->project, 'Search', 'Find anything.', description: 'One.');
        $this->kept = fn (): array => [InitiativeChange::query()->count(), DescriptionVersion::query()->count()];
    });

    test('creating one keeps who made it, and the description as version 1', function (Actor $actor, ?string $description) {
        $initiative = app(CreateInitiative::class)->handle($actor, $this->project, 'Labels', description: $description);

        $version = $initiative->descriptionVersions()->sole();
        expect($initiative->fresh()->actor->is($actor))->toBeTrue()
            ->and($version->only(['version', 'body', 'issue_id']))->toBe(['version' => 1, 'body' => $description, 'issue_id' => null])
            ->and($version->actor->is($actor))->toBeTrue()
            ->and($version->created_at->equalTo($initiative->fresh()->created_at))->toBeTrue()
            ->and(InitiativeChange::query()->count())->toBe(0);
    })->with([
        'a person' => [fn (): Actor => User::factory()->create()],
        'a program' => [fn (): Actor => Program::factory()->create()],
    ])->with(['a description' => 'Sort them.', 'none' => null]);

    test('one save of all three keeps two changes and a version, with one actor and time', function () {
        $program = Program::factory()->create();
        $this->travel(1)->hours();

        app(UpdateInitiative::class)->handle($program, $this->initiative, $this->initiative->textFingerprint(), 'Finding', null, 'Two.');

        $records = [...$this->initiative->fieldChanges()->get(), $this->initiative->latestDescriptionVersion()->sole()];
        expect(keptInitiativeChanges($this->initiative))->toBe([
            [InitiativeField::Name, 'Search', 'Finding'],
            [InitiativeField::Summary, 'Find anything.', null],
        ])
            ->and($this->initiative->descriptionVersions()->pluck('body', 'version')->all())->toBe([1 => 'One.', 2 => 'Two.'])
            ->and($this->initiative->actor->is($this->person))->toBeTrue();

        foreach ($records as $record) {
            expect($record->actor->is($program))->toBeTrue()
                ->and($record->created_at->equalTo($this->initiative->fresh()->updated_at))->toBeTrue()
                ->and($record->created_at->greaterThan($this->initiative->created_at))->toBeTrue();
        }
    });

    test('each text alone keeps only its own record', function (array $texts, array $changes, int $version) {
        app(UpdateInitiative::class)->handle($this->person, $this->initiative, $this->initiative->textFingerprint(), ...$texts);

        expect(keptInitiativeChanges($this->initiative))->toBe($changes)
            ->and($this->initiative->currentDescriptionVersion())->toBe($version);
    })->with([
        'the name' => [['search', 'Find anything.', 'One.'], [[InitiativeField::Name, 'Search', 'search']], 1],
        'the summary' => [['Search', 'Find it.', 'One.'], [[InitiativeField::Summary, 'Find anything.', 'Find it.']], 1],
        'the description' => [['Search', 'Find anything.', null], [], 2],
    ]);

    test('a status change keeps both as people read them, and who made it', function () {
        $program = Program::factory()->create();

        app(ChangeInitiativeStatus::class)->handle($program, $this->initiative, InitiativeStatus::InProgress);

        $change = InitiativeChange::query()->sole();
        expect(keptInitiativeChanges($this->initiative))->toBe([[InitiativeField::Status, 'Backlog', 'In Progress']])
            ->and($change->actor->is($program))->toBeTrue()
            ->and($change->created_at->equalTo($this->initiative->fresh()->updated_at))->toBeTrue()
            ->and($this->initiative->currentDescriptionVersion())->toBe(1);
    });

    test('nothing changed keeps nothing and leaves the initiative alone', function (Closure $save) {
        $before = $this->initiative->fresh()->getAttributes();
        $this->travel(1)->hours();

        $save($this->person, $this->initiative);

        expect($this->initiative->fresh()->getAttributes())->toBe($before)
            ->and(($this->kept)())->toBe([0, 1]);
    })->with([
        'the same texts' => [fn (User $person, Initiative $initiative) => app(UpdateInitiative::class)
            ->handle($person, $initiative, $initiative->textFingerprint(), 'Search', 'Find anything.', 'One.')],
        'other spaces and line endings around them' => [fn (User $person, Initiative $initiative) => app(UpdateInitiative::class)
            ->handle($person, $initiative, $initiative->textFingerprint(), ' Search ', " Find anything.\n", "\r\nOne.\r\n")],
        'the same status' => [fn (User $person, Initiative $initiative) => app(ChangeInitiativeStatus::class)
            ->handle($person, $initiative, InitiativeStatus::Backlog)],
    ]);

    test('a refused save keeps nothing', function () {
        Initiative::factory()->inProject($this->project)->create(['name' => 'Labels']);
        $save = fn (string $fingerprint, string $name) => refusal(fn () => app(UpdateInitiative::class)
            ->handle($this->person, $this->initiative, $fingerprint, $name, 'New.', 'New.'));

        expect($save('out of date', 'New'))->toHaveKey('initiative')
            ->and($save($this->initiative->textFingerprint(), 'labels'))->toHaveKey('name')
            ->and(($this->kept)())->toBe([0, 1]);
    });

    test("filling the description doesn't change it, so its history can't be skipped", function () {
        $this->initiative->update(['name' => 'Finding', 'description' => 'Skipped.']);

        expect($this->initiative->fresh())->name->toBe('Finding')->description->toBe('One.');
    });

    test('only the initiative itself is locked', function () {
        Issue::factory()->inProject($this->project)->create(['initiative_id' => $this->initiative->id]);
        $locks = [];
        DB::listen(function (QueryExecuted $query) use (&$locks): void {
            if (preg_match('/ for (update|share)$/', $query->sql) === 1) {
                $locks[] = $query->sql;
            }
        });

        app(UpdateInitiative::class)->handle($this->person, $this->initiative, $this->initiative->textFingerprint(), 'Finding', null, 'Two.');
        app(ChangeInitiativeStatus::class)->handle($this->person, $this->initiative, InitiativeStatus::Planned);

        expect($locks)->toBe(array_fill(0, 2, 'select * from "initiatives" where "initiatives"."id" = ? limit 1 for update'));
    });
});

describe('listing changes', function () {
    beforeEach(function () {
        $this->initiative = app(CreateInitiative::class)->handle($this->person, $this->project, 'Search', description: 'One.');
    });

    test('fields and edits of the description are listed together, newest first, but not what it was made with', function () {
        $program = Program::factory()->create();
        $this->travel(1)->minutes();
        app(UpdateInitiative::class)->handle($program, $this->initiative, $this->initiative->textFingerprint(), 'Search', null, 'Two.');
        $this->travel(1)->minutes();
        app(ChangeInitiativeStatus::class)->handle($this->person, $this->initiative, InitiativeStatus::Planned);
        $this->travel(1)->minutes();
        app(UpdateInitiative::class)->handle($this->person, $this->initiative, $this->initiative->textFingerprint(), 'Finding', 'Find it.', 'Three.');

        ['changes' => $changes, 'hasMore' => $hasMore] = app(ListInitiativeChanges::class)->handle($this->initiative);

        expect($changes->map(fn (InitiativeChange|DescriptionVersion $change): string|int => $change instanceof DescriptionVersion
            ? $change->version
            : $change->field->value)->all())->toBe(['summary', 'name', 3, 'status', 2])
            ->and($changes->map(fn (InitiativeChange|DescriptionVersion $change): bool => $change->actor->is($program))->all())
            ->toBe([false, false, false, false, true])
            ->and($changes[2]->getAttributes())->not->toHaveKey('body')
            ->and($hasMore)->toBeFalse();
    });

    test('the newest 100 are listed, and it says when there are more', function () {
        $actor = ['initiative_id' => $this->initiative->id, 'actor_type' => 'user', 'actor_id' => $this->person->id, 'created_at' => now()];
        InitiativeChange::query()->insert(array_map(fn (int $number): array => [
            ...$actor, 'field' => 'name', 'new_value' => "Name {$number}",
        ], range(1, 60)));
        DescriptionVersion::query()->insert(array_map(fn (int $version): array => [...$actor, 'version' => $version], range(2, 41)));

        ['changes' => $changes, 'hasMore' => $hasMore] = app(ListInitiativeChanges::class)->handle($this->initiative);
        expect($changes)->toHaveCount(100)->and($hasMore)->toBeFalse();

        $this->travel(1)->minutes();
        app(ChangeInitiativeStatus::class)->handle($this->person, $this->initiative, InitiativeStatus::Planned);

        ['changes' => $changes, 'hasMore' => $hasMore] = app(ListInitiativeChanges::class)->handle($this->initiative);
        expect($hasMore)->toBeTrue()
            ->and($changes)->toHaveCount(100)
            ->and($changes->first()->field)->toBe(InitiativeField::Status)
            ->and($changes->last()->version)->toBe(3);
    });
});

describe('the migration', function () {
    test("initiatives that already exist get version 1 with no actor, and issues' versions stay as they are", function () {
        $edited = Initiative::factory()->inProject($this->project)->create([
            'description' => "Old.\nText.", 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-05 10:00:00',
        ]);
        $empty = Initiative::factory()->inProject($this->project)->create(['description' => null]);
        $undated = Initiative::factory()->inProject($this->project)->create();
        Initiative::query()->toBase()->where('id', $undated->id)->update(['created_at' => '2026-12-02 09:00:00', 'updated_at' => null]);
        // Made and changed since, so down() has a history to lose.
        $recorded = app(CreateInitiative::class)->handle($this->person, $this->project, 'Search', description: 'One.');
        app(UpdateInitiative::class)->handle($this->person, $recorded, $recorded->textFingerprint(), 'Finding', null, 'Two.');
        $issue = Issue::factory()->inProject($this->project)->create();
        $issue->recordDescription('First.', $this->person);
        $issue->recordDescription(null, Program::factory()->create());
        $issueVersions = fn (): array => DB::table('description_versions')->where('issue_id', $issue->id)->orderBy('id')
            ->get(['id', 'issue_id', 'version', 'body', 'actor_type', 'actor_id', 'created_at'])->map(fn (object $row): array => (array) $row)->all();
        $before = $issueVersions();
        $migration = require database_path('migrations/2026_12_30_214330_add_actors_and_history_to_initiatives.php');

        $migration->down();

        $required = collect(Schema::getColumns('description_versions'))->where('nullable', false)->pluck('name')->all();
        expect($issueVersions())->toBe($before)->toHaveCount(2)
            ->and($required)->toEqualCanonicalizing(['id', 'issue_id', 'version', 'actor_type', 'actor_id'])
            ->and(Schema::hasColumn('description_versions', 'initiative_id'))->toBeFalse()
            ->and(Schema::hasColumn('initiatives', 'actor_type'))->toBeFalse()
            ->and(Schema::hasTable('initiative_changes'))->toBeFalse()
            ->and(DB::table('description_versions')->count())->toBe(2);

        $migration->up();

        expect($issueVersions())->toBe($before)
            ->and(DB::table('description_versions')->count())->toBe(6)
            ->and(InitiativeChange::query()->count())->toBe(0);

        foreach ([[$edited, '2026-12-05 10:00:00'], [$empty, null], [$undated, '2026-12-02 09:00:00'], [$recorded, null]] as [$initiative, $time]) {
            $initiative = $initiative->fresh();
            $version = $initiative->descriptionVersions()->sole();

            expect($initiative->actor)->toBeNull()
                ->and($version->only(['version', 'body', 'actor_type', 'actor_id']))
                ->toBe(['version' => 1, 'body' => $initiative->description, 'actor_type' => null, 'actor_id' => null])
                ->and($version->created_at->toDateTimeString())->toBe($time ?? $initiative->updated_at->toDateTimeString());
        }

        $edited = $edited->fresh();
        app(UpdateInitiative::class)->handle($this->person, $edited, $edited->textFingerprint(), $edited->name, $edited->summary, 'New.');

        expect($edited->descriptionVersions()->pluck('body', 'version')->all())->toBe([1 => "Old.\nText.", 2 => 'New.'])
            ->and($edited->latestDescriptionVersion->actor->is($this->person))->toBeTrue();
    });

    test('the database refuses a version of both, of neither, or with half an actor, and an issue’s with none', function (array $owners, array $actor) {
        $ids = [
            'issue_id' => Issue::factory()->create()->id,
            'initiative_id' => Initiative::factory()->create()->id,
        ];

        expect(fn () => DB::table('description_versions')->insert([
            'version' => 1, ...array_intersect_key($ids, array_flip($owners)), ...$actor,
        ]))->toThrow(QueryException::class, 'violates check constraint');
    })->with([
        'both' => [['issue_id', 'initiative_id'], ['actor_type' => 'user', 'actor_id' => 1]],
        'neither' => [[], ['actor_type' => 'user', 'actor_id' => 1]],
        'an issue’s with no actor' => [['issue_id'], []],
        'an issue’s with half an actor' => [['issue_id'], ['actor_type' => 'user']],
        'an initiative’s with half an actor' => [['initiative_id'], ['actor_id' => 1]],
    ]);

    test('the database refuses the same version of an initiative twice', function () {
        $version = ['initiative_id' => Initiative::factory()->create()->id, 'version' => 1];
        DB::table('description_versions')->insert($version);

        expect(fn () => DB::table('description_versions')->insert($version))->toThrow(UniqueConstraintViolationException::class);
    });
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

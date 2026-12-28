<?php

use App\Actions\Issues\AddIssueLabels;
use App\Actions\Issues\ChangeIssueStatus;
use App\Actions\Issues\CreateIssue;
use App\Actions\Issues\RemoveIssueLabels;
use App\Actions\Issues\SetIssueParent;
use App\Contracts\Actor;
use App\Enums\IssueField;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\IssueChange;
use App\Models\Label;
use App\Models\LabelGroup;
use App\Models\Program;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->project = Project::factory()->create(['key' => 'HUB']);
    $this->person = User::factory()->create(['name' => 'Test Person', 'email' => 'person@example.com']);
});

/**
 * Make an issue in a project, by the test's person unless an actor is given.
 *
 * @param  array<string, mixed>  $arguments
 */
function makeIssue(Project $project, User $reporter, string $title = 'An issue', array $arguments = []): Issue
{
    return app(CreateIssue::class)->handle(
        actor: $arguments['actor'] ?? $reporter,
        project: $project,
        reporter: $reporter,
        title: $title,
        description: $arguments['description'] ?? null,
        status: $arguments['status'] ?? IssueStatus::Triage,
        priority: $arguments['priority'] ?? IssuePriority::None,
        initiative: $arguments['initiative'] ?? null,
        parent: $arguments['parent'] ?? null,
        labels: $arguments['labels'] ?? null,
        creationKey: $arguments['creationKey'] ?? null,
    );
}

describe('asking twice for one issue', function () {
    beforeEach(function () {
        $this->key = (string) Str::uuid();
        // An issue made by another request with the same key.
        $this->makeOther = fn (Project $project): Issue => Issue::factory()->inProject($project)
            ->create(['title' => 'Made by the other'])->forceFill(['creation_key' => $this->key]);
    });

    test('the same key gives the issue already made, as it is, even when the second would be refused', function (string $title, bool $elsewhere) {
        $made = makeIssue($this->project, $this->person, 'Fix the widget', ['creationKey' => $this->key]);

        $again = makeIssue($elsewhere ? Project::factory()->create() : $this->project, $this->person, $title, ['creationKey' => $this->key, 'priority' => IssuePriority::High]);

        expect($made->wasRecentlyCreated)->toBeTrue()
            ->and($again->wasRecentlyCreated)->toBeFalse()
            ->and($again->is($made))->toBeTrue()
            ->and($again->only(['title', 'priority']))->toBe(['title' => 'Fix the widget', 'priority' => IssuePriority::None])
            ->and(Issue::query()->count())->toBe(1)
            ->and((int) Project::query()->sum('last_issue_number'))->toBe(1);
    })->with([
        'the same again' => ['Fix the widget', false],
        'a title that would be refused' => ['', false],
        'another project' => ['Fix the widget', true],
    ]);

    test('other keys, and none, give other issues', function () {
        foreach ([$this->key, (string) Str::uuid(), null, null] as $key) {
            makeIssue($this->project, $this->person, 'Fix the widget', ['creationKey' => $key]);
        }

        expect(Issue::query()->orderBy('id')->pluck('number')->all())->toBe([1, 2, 3, 4]);
    });

    test("a key that isn't a UUID is the caller's mistake, refused before anything is asked of the database", function (string $key) {
        DB::enableQueryLog();

        expect(fn () => makeIssue($this->project, $this->person, 'Fix the widget', ['creationKey' => $key]))
            ->toThrow(LogicException::class, "An issue's creation key has to be a UUID.")
            ->and(DB::getQueryLog())->toBe([])
            ->and(Issue::query()->count())->toBe(0);
    })->with([
        'empty' => [''],
        'other text' => ['fix-the-widget'],
        'a UUID with more after it' => ['0b7c1a52-6f0e-4d3a-9c55-2f1f0a7e4b11 '],
    ]);

    test('one made between the first look and the lock is given, and no number is taken', function () {
        $looks = 0;
        $rolledBack = 0;
        DB::listen(function (QueryExecuted $query) use (&$looks): void {
            if (str_starts_with($query->sql, 'select') && str_contains($query->sql, '"creation_key"') && ++$looks === 1) {
                ($this->makeOther)($this->project)->save();
            }
        });
        // Without the look under the lock, the unique index would refuse this one, which gives the same issue in the end.
        Event::listen(TransactionRolledBack::class, function () use (&$rolledBack): void {
            $rolledBack++;
        });

        $issue = makeIssue($this->project, $this->person, 'Mine', ['creationKey' => $this->key]);

        expect($issue->title)->toBe('Made by the other')
            ->and($looks)->toBe(2)
            ->and($rolledBack)->toBe(0)
            ->and(Issue::query()->count())->toBe(1)
            ->and($this->project->fresh()->last_issue_number)->toBe(1);
    });

    test('one made in another project while this one is being saved is given, and the number is given back', function () {
        $other = Project::factory()->create(['key' => 'SHED']);
        $looks = 0;
        // Tests have one connection, so the other request's issue goes when this one is rolled back. It's put in again then,
        // as if it had been there all along.
        DB::listen(function (QueryExecuted $query) use (&$looks, $other): void {
            if (str_starts_with($query->sql, 'select') && str_contains($query->sql, '"creation_key"') && ++$looks === 2) {
                ($this->makeOther)($other)->save();
            }
        });
        Event::listen(TransactionRolledBack::class, fn () => ($this->makeOther)($other)->save());

        $issue = makeIssue($this->project, $this->person, 'Mine', ['creationKey' => $this->key]);

        expect($issue->identifier())->toBe('SHED-1')
            ->and($issue->wasRecentlyCreated)->toBeFalse()
            ->and(Issue::query()->count())->toBe(1)
            ->and($this->project->fresh()->last_issue_number)->toBe(0);
    });
});

describe('numbering', function () {
    test('issues are numbered from 1 in each project, and the counter follows', function () {
        $other = Project::factory()->create(['key' => 'CTLN']);

        $first = makeIssue($this->project, $this->person);
        $second = makeIssue($this->project, $this->person);
        $elsewhere = makeIssue($other, $this->person);

        expect($first->number)->toBe(1)
            ->and($second->number)->toBe(2)
            ->and($elsewhere->number)->toBe(1)
            ->and($this->project->fresh()->last_issue_number)->toBe(2)
            ->and($other->fresh()->last_issue_number)->toBe(1);
    });

    test('two copies of a project loaded before either issue is made still give 1 and 2', function () {
        $one = Project::query()->find($this->project->id);
        $two = Project::query()->find($this->project->id);

        $first = makeIssue($one, $this->person);
        $second = makeIssue($two, $this->person);

        expect([$first->number, $second->number])->toBe([1, 2])
            ->and($this->project->fresh()->last_issue_number)->toBe(2);
    });

    test('the database refuses a second issue with the same number in a project, but not in another', function () {
        $issue = makeIssue($this->project, $this->person);
        $other = Project::factory()->create();

        $copy = fn (Project $project) => DB::table('issues')->insert([
            'project_id' => $project->id,
            'number' => $issue->number,
            'title' => 'A copy',
            'status' => 'triage',
            'priority' => 0,
            'reporter_id' => $this->person->id,
            'actor_type' => 'user',
            'actor_id' => $this->person->id,
        ]);

        // In a transaction of its own: a statement that fails on Postgres ends the whole one it's in.
        expect(fn () => DB::transaction(fn () => $copy($this->project)))->toThrow(UniqueConstraintViolationException::class);

        $copy($other);

        expect(DB::table('issues')->where('number', 1)->count())->toBe(2);
    });

    test('a refused issue takes no number', function (Closure $arguments) {
        makeIssue($this->project, $this->person);

        [$title, $extra] = $arguments();

        expect(refusal(fn () => makeIssue($this->project, $this->person, $title, $extra)))->not->toBe([])
            ->and(Issue::query()->count())->toBe(1)
            ->and($this->project->fresh()->last_issue_number)->toBe(1);

        expect(makeIssue($this->project, $this->person)->number)->toBe(2);
    })->with([
        'an empty title' => fn () => ['   ', []],
        'a title too long' => fn () => [str_repeat('a', 256), []],
        'an initiative from another project' => fn () => ['An issue', ['initiative' => Initiative::factory()->create()]],
        'two Type labels' => function () {
            $type = LabelGroup::factory()->pickOne()->create(['name' => 'Type']);

            return ['An issue', ['labels' => Label::factory()->count(2)->inGroup($type)->create()]];
        },
    ]);

    test('a reporter who has been removed is refused with a message, and takes no number', function (?string $creationKey) {
        $gone = User::factory()->create(['name' => 'Rae Reporter']);
        User::query()->whereKey($gone->id)->delete();

        expect(refusal(fn () => makeIssue($this->project, $gone, arguments: ['actor' => $this->person, 'creationKey' => $creationKey])))
            ->toBe(['reporter' => ["Rae Reporter isn't in Hub any more. Choose another reporter."]])
            ->and(Issue::query()->count())->toBe(0)
            ->and($this->project->fresh()->last_issue_number)->toBe(0);
    })->with(['without a creation key' => [null], 'with one' => ['0b7c1a52-6f0e-4d3a-9c55-2f1f0a7e4b11']]);

    /**
     * The tests have one connection, so that a removal waits can't be shown, only that the lock it waits for is asked for.
     */
    test('the project is locked, then the parent, then the reporter, before the issue is saved', function (?string $creationKey) {
        $parent = makeIssue($this->project, $this->person);
        DB::enableQueryLog();
        makeIssue($this->project, $this->person, arguments: ['parent' => $parent, 'creationKey' => $creationKey]);

        $steps = collect(DB::getQueryLog())->pluck('query')
            ->map(fn (string $sql): ?string => preg_match('/^select \* from "(\w+)" .* for (?:update|share)$|^insert into "(issues)"/', $sql, $match) === 1
                ? ($match[1] ?: 'saved')
                : null)
            ->filter()->unique()->values()->all();

        expect($steps)->toBe(['projects', 'issues', 'users', 'saved']);
    })->with(['without a creation key' => [null], 'with one' => ['0b7c1a52-6f0e-4d3a-9c55-2f1f0a7e4b11']]);

    test('an issue that fails after taking its number gives the number back', function () {
        makeIssue($this->project, $this->person);

        // The database refuses an issue with no actor.
        expect(fn () => makeIssue($this->project, $this->person, arguments: ['actor' => User::factory()->make()]))
            ->toThrow(QueryException::class);

        expect(Issue::query()->count())->toBe(1)
            ->and(DB::table('projects')->where('id', $this->project->id)->value('last_issue_number'))->toBe(1)
            ->and(makeIssue($this->project, $this->person)->number)->toBe(2);
    });

    test("the factory's issues take numbers from the counter, so CreateIssue carries on after them", function () {
        $made = Issue::factory()->inProject($this->project)->create();

        expect($made->number)->toBe(1)
            ->and(makeIssue($this->project, $this->person)->number)->toBe(2);
    });
});

describe('what an issue keeps', function () {
    test('null bytes are taken out of the title, which is refused if that leaves nothing', function () {
        expect(makeIssue($this->project, $this->person, "\0 Fix the\0 widget")->fresh()->title)->toBe('Fix the widget')
            ->and(refusal(fn () => makeIssue($this->project, $this->person, "\0 \0")))->toHaveKey('title');
    });

    test('the title is trimmed, an empty description is null, and it starts in Triage with no priority', function () {
        $issue = makeIssue($this->project, $this->person, '  Fix the widget  ', ['description' => '   ']);

        expect($issue->fresh())
            ->title->toBe('Fix the widget')
            ->description->toBeNull()
            ->status->toBe(IssueStatus::Triage)
            ->priority->toBe(IssuePriority::None)
            ->reporter_id->toBe($this->person->id)
            ->and($issue->identifier())->toBe('HUB-1');
    });

    test('a program can make an issue whose reporter is a person', function () {
        $program = Program::factory()->create(['name' => 'Factory']);

        $issue = makeIssue($this->project, $this->person, 'From the factory', ['actor' => $program]);

        $this->assertDatabaseHas('issues', [
            'id' => $issue->id,
            'actor_type' => 'program',
            'actor_id' => $program->id,
            'reporter_id' => $this->person->id,
        ]);
        expect($issue->fresh()->actor->is($program))->toBeTrue()
            ->and($issue->fresh()->reporter->is($this->person))->toBeTrue();
    });

    test("priority is stored as Linear's number and read back as the enum", function () {
        $issue = makeIssue($this->project, $this->person, 'Urgent', ['priority' => IssuePriority::Urgent]);

        $this->assertDatabaseHas('issues', ['id' => $issue->id, 'priority' => 1]);
        expect($issue->fresh()->priority)->toBe(IssuePriority::Urgent);
    });

    test('an issue can belong to an initiative in its project', function () {
        $initiative = Initiative::factory()->inProject($this->project)->create();

        $issue = makeIssue($this->project, $this->person, 'Part of it', ['initiative' => $initiative]);

        expect($issue->fresh()->initiative->is($initiative))->toBeTrue()
            ->and($initiative->issues()->pluck('id')->all())->toBe([$issue->id]);
    });

    test('an initiative from another project is refused, on the initiative', function () {
        $initiative = Initiative::factory()->create();

        expect(refusal(fn () => makeIssue($this->project, $this->person, 'X', ['initiative' => $initiative])))
            ->toHaveKey('initiative');
    });

    test('the branch name uses the key, the number and the current title', function () {
        $issue = makeIssue($this->project, $this->person, 'Fix the widget');

        expect($issue->branchName())->toBe('feature/hub-1-fix-the-widget');

        $issue->update(['title' => 'Mend the widget']);

        expect($issue->fresh()->branchName())->toBe('feature/hub-1-mend-the-widget');
    });
});

describe('labels', function () {
    beforeEach(function () {
        $type = LabelGroup::factory()->pickOne()->create(['name' => 'Type']);
        $platform = LabelGroup::factory()->pickAny()->create(['name' => 'Platform']);

        $this->bug = Label::factory()->inGroup($type)->create(['name' => 'Bug']);
        $this->feature = Label::factory()->inGroup($type)->create(['name' => 'Feature']);
        $this->web = Label::factory()->inGroup($platform)->create(['name' => 'Web']);
        $this->ios = Label::factory()->inGroup($platform)->create(['name' => 'iOS']);
    });

    test('an issue is made with its labels', function () {
        $issue = makeIssue($this->project, $this->person, 'X', ['labels' => new Collection([$this->bug, $this->web, $this->ios])]);

        expect($issue->labels()->pluck('name')->all())->toEqualCanonicalizing(['Bug', 'iOS', 'Web']);
    });

    test('two labels from a pick-one group are refused when making an issue', function () {
        $errors = refusal(fn () => makeIssue($this->project, $this->person, 'X', ['labels' => new Collection([$this->bug, $this->feature])]));

        expect($errors['labels'])->toBe(['An issue can have only one Type label: Bug and Feature.'])
            ->and(Issue::query()->count())->toBe(0);
    });

    test('a second label from a pick-one group is refused when adding', function () {
        $issue = makeIssue($this->project, $this->person, 'X', ['labels' => new Collection([$this->bug])]);

        expect(refusal(fn () => app(AddIssueLabels::class)->handle($this->person, $issue, new Collection([$this->feature]))))
            ->toHaveKey('labels')
            ->and($issue->labels()->pluck('name')->all())->toBe(['Bug']);
    });

    test('any number from a pick-any group can be added', function () {
        $issue = makeIssue($this->project, $this->person);

        app(AddIssueLabels::class)->handle($this->person, $issue, new Collection([$this->web, $this->ios]));

        expect($issue->labels()->count())->toBe(2);
    });

    test('a retired label is refused', function () {
        $retired = Label::factory()->retired()->create();
        $issue = makeIssue($this->project, $this->person);

        expect(refusal(fn () => app(AddIssueLabels::class)->handle($this->person, $issue, new Collection([$retired]))))->toHaveKey('labels')
            ->and(refusal(fn () => makeIssue($this->project, $this->person, 'Y', ['labels' => new Collection([$retired])])))->toHaveKey('labels');
    });

    test('a Type label is swapped by removing it, then adding the other', function () {
        $issue = makeIssue($this->project, $this->person, 'X', ['labels' => new Collection([$this->bug])]);

        app(RemoveIssueLabels::class)->handle($this->person, $issue, new Collection([$this->bug]));
        app(AddIssueLabels::class)->handle($this->person, $issue, new Collection([$this->feature]));

        expect($issue->labels()->pluck('name')->all())->toBe(['Feature']);
    });

    test('adding a label already there changes nothing, and adding a new one touches the issue', function () {
        $issue = makeIssue($this->project, $this->person, 'X', ['labels' => new Collection([$this->bug])]);
        $made = $issue->fresh()->updated_at;

        $this->travel(1)->minute();
        app(AddIssueLabels::class)->handle($this->person, $issue, new Collection([$this->bug]));

        expect($issue->labels()->count())->toBe(1)
            ->and($issue->fresh()->updated_at->equalTo($made))->toBeTrue();

        app(AddIssueLabels::class)->handle($this->person, $issue, new Collection([$this->web]));

        expect($issue->labels()->count())->toBe(2)
            ->and($issue->fresh()->updated_at->greaterThan($made))->toBeTrue();
    });
});

describe('status', function () {
    test('making an issue records its first status as a change from nothing, with its actor', function () {
        $program = Program::factory()->create();

        $issue = makeIssue($this->project, $this->person, 'X', ['actor' => $program, 'status' => IssueStatus::Backlog]);

        $change = $issue->statusChanges()->sole();

        expect($change->from_status)->toBeNull()
            ->and($change->to_status)->toBe(IssueStatus::Backlog)
            ->and($change->actor->is($program))->toBeTrue();
    });

    test('In Progress sets started_at the first time only', function () {
        $issue = makeIssue($this->project, $this->person, 'X', ['status' => IssueStatus::Todo]);

        expect($issue->started_at)->toBeNull();

        app(ChangeIssueStatus::class)->handle($this->person, $issue, IssueStatus::InProgress);
        $started = $issue->fresh()->started_at;

        expect($started)->not->toBeNull();

        $this->travel(1)->hour();
        app(ChangeIssueStatus::class)->handle($this->person, $issue, IssueStatus::Todo);
        app(ChangeIssueStatus::class)->handle($this->person, $issue, IssueStatus::InProgress);

        expect($issue->fresh()->started_at->equalTo($started))->toBeTrue();
    });

    test('Done sets completed_at and reopening clears it', function () {
        $issue = makeIssue($this->project, $this->person);

        app(ChangeIssueStatus::class)->handle($this->person, $issue, IssueStatus::Done);

        expect($issue->fresh()->completed_at)->not->toBeNull();

        app(ChangeIssueStatus::class)->handle($this->person, $issue, IssueStatus::Todo);

        expect($issue->fresh()->completed_at)->toBeNull();
    });

    test('Canceled sets neither time', function () {
        $issue = makeIssue($this->project, $this->person);

        app(ChangeIssueStatus::class)->handle($this->person, $issue, IssueStatus::Canceled);

        expect($issue->fresh())->started_at->toBeNull()->completed_at->toBeNull();
    });

    test('each change is kept with its actor, and the same status again records nothing', function () {
        $issue = makeIssue($this->project, $this->person);
        $made = $issue->fresh()->updated_at;

        $this->travel(1)->minute();
        app(ChangeIssueStatus::class)->handle($this->person, $issue, IssueStatus::Triage);

        expect($issue->statusChanges()->count())->toBe(1)
            ->and($issue->fresh()->updated_at->equalTo($made))->toBeTrue();

        app(ChangeIssueStatus::class)->handle($this->person, $issue, IssueStatus::Todo);

        expect($issue->statusChanges()->get()->map(fn ($change) => [$change->from_status, $change->to_status])->all())
            ->toBe([[null, IssueStatus::Triage], [IssueStatus::Triage, IssueStatus::Todo]])
            ->and($issue->fresh()->status)->toBe(IssueStatus::Todo)
            ->and($issue->fresh()->updated_at->greaterThan($made))->toBeTrue();
    });

    test("who's working on it is whoever last moved it to In Progress", function () {
        $program = Program::factory()->create();
        $issue = makeIssue($this->project, $this->person, 'X', ['status' => IssueStatus::Todo]);

        expect($issue->lastMovedToInProgressBy())->toBeNull();

        app(ChangeIssueStatus::class)->handle($this->person, $issue, IssueStatus::InProgress);

        expect($issue->lastMovedToInProgressBy()?->is($this->person))->toBeTrue();

        app(ChangeIssueStatus::class)->handle($this->person, $issue, IssueStatus::Todo);
        app(ChangeIssueStatus::class)->handle($program, $issue, IssueStatus::InProgress);
        app(ChangeIssueStatus::class)->handle($this->person, $issue, IssueStatus::InReview);

        expect($issue->lastMovedToInProgressBy())->toBeInstanceOf(Program::class)
            ->and($issue->lastMovedToInProgressBy()?->is($program))->toBeTrue();
    });
});

describe('finding by identifier', function () {
    test('an issue is found by its identifier, in any case', function (string $identifier) {
        $issue = makeIssue($this->project, $this->person);
        makeIssue(Project::factory()->create(['key' => 'CTLN']), $this->person);

        expect(Issue::findByIdentifier($identifier)?->id)->toBe($issue->id);
    })->with(['HUB-1', 'hub-1', 'HUB-001', 'HUB-000000000001']);

    test('anything else finds nothing', function (string $identifier) {
        makeIssue($this->project, $this->person);

        expect(Issue::findByIdentifier($identifier))->toBeNull();
    })->with(['HUB-99', 'XYZ-1', 'HUB', 'HUB-x', 'HUB-2147483647', 'HUB-99999999999']);

    // Postgres throws on comparing its integer column with a bigger number, so check that no query is made.
    test('a number too big for the column is never looked up', function (string $identifier) {
        DB::enableQueryLog();

        expect(Issue::findByIdentifier($identifier))->toBeNull()
            ->and(DB::getQueryLog())->toBe([]);
    })->with(['HUB-2147483648', 'HUB-99999999999', 'HUB-99999999999999999999']);
});

describe('parents', function () {
    test('a sub-issue has its parent, and the parent lists it', function () {
        $parent = makeIssue($this->project, $this->person, 'Parent');
        $child = makeIssue($this->project, $this->person, 'Child', ['parent' => $parent]);

        expect($child->parent->is($parent))->toBeTrue()
            ->and($parent->children()->pluck('id')->all())->toBe([$child->id]);
    });

    test("an issue can't be its own parent", function () {
        $issue = makeIssue($this->project, $this->person);

        expect(refusal(fn () => app(SetIssueParent::class)->handle($this->person, $issue, $issue)))
            ->toBe(['parent' => ["An issue can't be its own parent."]])
            ->and(IssueChange::query()->count())->toBe(0);
    });

    test("an issue can't be put under its child or its grandchild", function () {
        $top = makeIssue($this->project, $this->person, 'Top');
        $child = makeIssue($this->project, $this->person, 'Child', ['parent' => $top]);
        $grandchild = makeIssue($this->project, $this->person, 'Grandchild', ['parent' => $child]);

        expect(refusal(fn () => app(SetIssueParent::class)->handle($this->person, $top, $child)))
            ->toBe(['parent' => ["HUB-2 is under HUB-1, so it can't be its parent."]])
            ->and(refusal(fn () => app(SetIssueParent::class)->handle($this->person, $top, $grandchild)))
            ->toBe(['parent' => ["HUB-3 is under HUB-1, so it can't be its parent."]])
            ->and($top->fresh()->parent_id)->toBeNull()
            ->and(IssueChange::query()->count())->toBe(0);
    });

    test('a parent can be in another project, and null clears it', function () {
        $issue = makeIssue($this->project, $this->person);
        $elsewhere = makeIssue(Project::factory()->create(), $this->person);

        app(SetIssueParent::class)->handle($this->person, $issue, $elsewhere);

        expect($issue->fresh()->parent_id)->toBe($elsewhere->id);

        app(SetIssueParent::class)->handle($this->person, $issue, null);

        expect($issue->fresh()->parent_id)->toBeNull();
    });

    test('setting, changing and clearing a parent are kept on the sub-issue only, with who and when', function (Actor $actor) {
        $this->freezeSecond();
        [$issue, $first, $second] = [
            makeIssue($this->project, $this->person),
            makeIssue($this->project, $this->person),
            makeIssue($this->project, $this->person),
        ];

        foreach ([$first, $second, null] as $parent) {
            $this->travel(1)->hours();
            app(SetIssueParent::class)->handle($actor, $issue, $parent);
            expect($issue->fieldChanges()->reorder('id', 'desc')->first()->created_at->equalTo($issue->fresh()->updated_at))->toBeTrue();
        }

        $kept = IssueChange::query()->orderBy('id')->get();
        expect($kept->map(fn (IssueChange $change): array => [$change->issue_id, $change->field, $change->old_value, $change->new_value])->all())->toBe([
            [$issue->id, IssueField::Parent, null, 'HUB-2'],
            [$issue->id, IssueField::Parent, 'HUB-2', 'HUB-3'],
            [$issue->id, IssueField::Parent, 'HUB-3', null],
        ])->and($kept->every(fn (IssueChange $change): bool => $change->actor->is($actor)))->toBeTrue();
    })->with([
        'a person' => [fn (): Actor => User::factory()->create()],
        'a program' => [fn (): Actor => Program::factory()->create()],
    ]);

    test('the parent it already has, one it starts with, and no parent again keep nothing', function () {
        $parent = makeIssue($this->project, $this->person);
        $child = makeIssue($this->project, $this->person, 'Child', ['parent' => $parent]);
        $updated = $child->fresh()->updated_at;

        $this->travel(1)->hours();
        app(SetIssueParent::class)->handle($this->person, $child, $parent);
        app(SetIssueParent::class)->handle($this->person, $parent, null);

        expect(IssueChange::query()->count())->toBe(0)
            ->and($child->fresh()->updated_at->equalTo($updated))->toBeTrue();
    });
});

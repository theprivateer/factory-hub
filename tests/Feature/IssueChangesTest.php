<?php

use App\Actions\Issues\AddIssueLabels;
use App\Actions\Issues\ChangeIssueDescription;
use App\Actions\Issues\ChangeIssueInitiative;
use App\Actions\Issues\ChangeIssuePriority;
use App\Actions\Issues\ChangeIssueReporter;
use App\Actions\Issues\ChangeIssueStatus;
use App\Actions\Issues\ChangeIssueTitle;
use App\Actions\Issues\ChooseIssueLabel;
use App\Actions\Issues\CreateIssue;
use App\Actions\Issues\LinkIssues;
use App\Actions\Issues\ListIssueChanges;
use App\Actions\Issues\MoveIssue;
use App\Actions\Issues\RemoveIssueLabels;
use App\Actions\Issues\SetIssueParent;
use App\Actions\Issues\TriageIssue;
use App\Actions\Issues\UnlinkIssues;
use App\Contracts\Actor;
use App\Enums\IssueField;
use App\Enums\IssueLinkType;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\DescriptionVersion;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\IssueChange;
use App\Models\IssueStatusChange;
use App\Models\Label;
use App\Models\LabelGroup;
use App\Models\Program;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

beforeEach(function () {
    $this->project = Project::factory()->create(['key' => 'HUB']);
    $this->person = User::factory()->create(['name' => 'Ada Member']);
});

/**
 * An issue's kept changes, oldest first, as the field, the old value and the new one.
 *
 * @return list<array{IssueField, string|null, string|null}>
 */
function keptChanges(Issue $issue): array
{
    return $issue->fieldChanges()->get()
        ->map(fn (IssueChange $change): array => [$change->field, $change->old_value, $change->new_value])
        ->all();
}

dataset('actors', [
    'a person' => [fn (): Actor => User::factory()->create()],
    'a program' => [fn (): Actor => Program::factory()->create()],
]);

test('changing a field saves it, updates the issue, and keeps who changed it from what to what, and when', function (Closure $change, IssueField $field, ?string $old, string $new, Actor $actor) {
    $issue = Issue::factory()->inProject($this->project)->create([
        'title' => 'Mend the gate',
        'reporter_id' => $this->person->id,
    ]);
    $before = $issue->updated_at;

    $this->travel(1)->hours();
    [$attribute, $value] = $change->call($this, $actor, $issue);

    $kept = IssueChange::query()->sole();
    expect($issue->fresh()->getAttribute($attribute))->toBe($value)
        ->and($issue->getAttribute($attribute))->toBe($value)
        ->and($issue->fresh()->updated_at->greaterThan($before))->toBeTrue()
        ->and(keptChanges($issue))->toBe([[$field, $old, $new]])
        ->and($kept->actor->is($actor))->toBeTrue()
        ->and($kept->created_at->equalTo($issue->fresh()->updated_at))->toBeTrue();
})->with([
    'title' => [function (Actor $actor, Issue $issue) {
        app(ChangeIssueTitle::class)->handle($actor, $issue, "  Mend\0 the fence ");

        return ['title', 'Mend the fence'];
    }, IssueField::Title, 'Mend the gate', 'Mend the fence'],
    'priority' => [function (Actor $actor, Issue $issue) {
        app(ChangeIssuePriority::class)->handle($actor, $issue, IssuePriority::High);

        return ['priority', IssuePriority::High];
    }, IssueField::Priority, 'No priority', 'High'],
    'reporter' => [function (Actor $actor, Issue $issue) {
        $reporter = User::factory()->create(['name' => 'Rae Reporter']);
        app(ChangeIssueReporter::class)->handle($actor, $issue, $reporter);

        return ['reporter_id', $reporter->id];
    }, IssueField::Reporter, 'Ada Member', 'Rae Reporter'],
    'initiative' => [function (Actor $actor, Issue $issue) {
        $initiative = Initiative::factory()->inProject($this->project)->create(['name' => 'Garden']);
        app(ChangeIssueInitiative::class)->handle($actor, $issue, $initiative);

        return ['initiative_id', $initiative->id];
    }, IssueField::Initiative, null, 'Garden'],
])->with('actors');

test('taking an issue out of its initiative keeps the one it was in', function () {
    $initiative = Initiative::factory()->inProject($this->project)->create(['name' => 'Garden']);
    $issue = Issue::factory()->inProject($this->project)->create(['initiative_id' => $initiative->id]);

    app(ChangeIssueInitiative::class)->handle($this->person, $issue, null);

    expect($issue->fresh()->initiative_id)->toBeNull()
        ->and(keptChanges($issue))->toBe([[IssueField::Initiative, 'Garden', null]]);
});

test('the same value again keeps nothing and leaves the issue alone', function () {
    $initiative = Initiative::factory()->inProject($this->project)->create();
    $issue = Issue::factory()->inProject($this->project)->create(['initiative_id' => $initiative->id]);
    $before = $issue->updated_at;

    $this->travel(1)->hours();
    app(ChangeIssueTitle::class)->handle($this->person, $issue, " {$issue->title} ");
    app(ChangeIssuePriority::class)->handle($this->person, $issue, $issue->priority);
    app(ChangeIssueReporter::class)->handle($this->person, $issue, $issue->reporter);
    app(ChangeIssueInitiative::class)->handle($this->person, $issue, $initiative);

    expect(IssueChange::query()->count())->toBe(0)
        ->and($issue->fresh()->updated_at->equalTo($before))->toBeTrue();
});

test('a blank or over-long title is refused', function (string $title) {
    $issue = Issue::factory()->inProject($this->project)->create(['title' => 'Mend the gate']);

    expect(refusal(fn () => app(ChangeIssueTitle::class)->handle($this->person, $issue, $title)))->toHaveKey('title')
        ->and($issue->fresh()->title)->toBe('Mend the gate')
        ->and(IssueChange::query()->count())->toBe(0);
})->with(['blank' => "  \n ", '256 characters' => str_repeat('a', 256)]);

test('a title of 255 characters is kept', function () {
    $issue = Issue::factory()->inProject($this->project)->create();

    app(ChangeIssueTitle::class)->handle($this->person, $issue, str_repeat('é', 255));

    expect($issue->fresh()->title)->toBe(str_repeat('é', 255));
});

test("another project's initiative is refused", function () {
    $issue = Issue::factory()->inProject($this->project)->create();
    $initiative = Initiative::factory()->create(['name' => 'Elsewhere']);

    expect(refusal(fn () => app(ChangeIssueInitiative::class)->handle($this->person, $issue, $initiative)))
        ->toBe(['initiative' => ['Elsewhere is in another project.']])
        ->and($issue->fresh()->initiative_id)->toBeNull()
        ->and(IssueChange::query()->count())->toBe(0);
});

describe('labels', function () {
    beforeEach(function () {
        $type = LabelGroup::factory()->pickOne()->create(['name' => 'Type']);
        $platform = LabelGroup::factory()->pickAny()->create(['name' => 'Platform']);
        $this->bug = Label::factory()->inGroup($type)->create(['name' => 'Bug']);
        $this->feature = Label::factory()->inGroup($type)->create(['name' => 'Feature']);
        $this->web = Label::factory()->inGroup($platform)->create(['name' => 'Web']);
        $this->ios = Label::factory()->inGroup($platform)->create(['name' => 'iOS']);
        $this->issue = Issue::factory()->inProject($this->project)->create();
    });

    test('each label added or removed is kept, and those already there or not there are not', function (Actor $actor) {
        app(AddIssueLabels::class)->handle($actor, $this->issue, new Collection([$this->bug]));
        app(AddIssueLabels::class)->handle($actor, $this->issue, new Collection([$this->bug, $this->web, $this->web, $this->ios]));
        app(RemoveIssueLabels::class)->handle($actor, $this->issue, new Collection([$this->web, $this->feature]));

        expect(keptChanges($this->issue))->toBe([
            [IssueField::Label, null, 'Bug'],
            [IssueField::Label, null, 'Web'],
            [IssueField::Label, null, 'iOS'],
            [IssueField::Label, 'Web', null],
        ])
            ->and($this->issue->labels()->pluck('name')->all())->toEqualCanonicalizing(['Bug', 'iOS'])
            ->and(IssueChange::query()->get()->every(fn (IssueChange $change): bool => $change->actor->is($actor)))->toBeTrue();
    })->with('actors');

    test('removing a label it does not have leaves the issue alone', function () {
        $before = $this->issue->updated_at;

        $this->travel(1)->hours();
        app(RemoveIssueLabels::class)->handle($this->person, $this->issue, new Collection([$this->bug]));

        expect($this->issue->fresh()->updated_at->equalTo($before))->toBeTrue()
            ->and(IssueChange::query()->count())->toBe(0);
    });

    test('choosing a pick-one label swaps it for the other, and leaves the rest', function () {
        $this->issue->labels()->attach([$this->bug->id, $this->web->id]);

        app(ChooseIssueLabel::class)->handle($this->person, $this->issue, $this->feature);
        app(ChooseIssueLabel::class)->handle($this->person, $this->issue, $this->ios);

        expect($this->issue->labels()->pluck('name')->all())->toEqualCanonicalizing(['Feature', 'iOS', 'Web'])
            ->and(keptChanges($this->issue))->toBe([
                [IssueField::Label, 'Bug', null],
                [IssueField::Label, null, 'Feature'],
                [IssueField::Label, null, 'iOS'],
            ]);
    });

    test('labels in no group are not swapped for each other', function () {
        [$one, $two] = Label::factory()->count(2)->create();

        app(ChooseIssueLabel::class)->handle($this->person, $this->issue, $one);
        app(ChooseIssueLabel::class)->handle($this->person, $this->issue, $two);

        expect($this->issue->labels()->count())->toBe(2);
    });

    test('a refused label leaves the one it would have replaced', function () {
        $this->issue->labels()->attach($this->bug);
        $this->feature->forceFill(['retired_at' => now()])->save();

        expect(refusal(fn () => app(ChooseIssueLabel::class)->handle($this->person, $this->issue, $this->feature)))
            ->toBe(['labels' => ["Feature is retired and can't be added."]])
            ->and($this->issue->labels()->pluck('name')->all())->toBe(['Bug'])
            ->and(IssueChange::query()->count())->toBe(0);
    });
});

describe('moving', function () {
    test('an issue moves from any status to any other but Duplicate', function () {
        foreach (IssueStatus::cases() as $from) {
            foreach (IssueStatus::cases() as $to) {
                if ($from === $to || $to === IssueStatus::Duplicate) {
                    continue;
                }

                $issue = Issue::factory()->inProject($this->project)->withStatus($from)->create();

                app(MoveIssue::class)->handle($this->person, $issue, $from, $to);

                $change = $issue->statusChanges()->sole();
                expect($issue->status)->toBe($to)
                    ->and($issue->fresh()->status)->toBe($to)
                    ->and([$change->from_status, $change->to_status])->toBe([$from, $to])
                    ->and($change->actor->is($this->person))->toBeTrue();
            }
        }
    });

    test('moving to Duplicate links the original, and moving out removes the link', function () {
        $issue = Issue::factory()->inProject($this->project)->withStatus(IssueStatus::Todo)->create();
        $original = Issue::factory()->create();

        app(MoveIssue::class)->handle($this->person, $issue, IssueStatus::Todo, IssueStatus::Duplicate, $original);

        expect($issue->fresh()->status)->toBe(IssueStatus::Duplicate)
            ->and($issue->fresh()->issuesLinkedAs(IssueLinkType::DuplicateOf)->modelKeys())->toBe([$original->id]);

        app(MoveIssue::class)->handle($this->person, $issue, IssueStatus::Duplicate, IssueStatus::Backlog);

        expect($issue->fresh()->status)->toBe(IssueStatus::Backlog)
            ->and($issue->outgoingLinks()->count())->toBe(0);
    });

    test('moving to Duplicate with no original is refused', function () {
        $issue = Issue::factory()->inProject($this->project)->withStatus(IssueStatus::Todo)->create();

        expect(refusal(fn () => app(MoveIssue::class)->handle($this->person, $issue, IssueStatus::Todo, IssueStatus::Duplicate)))
            ->toBe(['status' => ["Say which issue it's a duplicate of."]])
            ->and($issue->fresh()->status)->toBe(IssueStatus::Todo);
    });

    test('moving out of Done clears when it was completed, and keeps when it was started', function () {
        $issue = Issue::factory()->inProject($this->project)->create();
        app(ChangeIssueStatus::class)->handle($this->person, $issue, IssueStatus::InProgress);
        app(ChangeIssueStatus::class)->handle($this->person, $issue, IssueStatus::Done);
        $started = $issue->started_at;

        app(MoveIssue::class)->handle($this->person, $issue, IssueStatus::Done, IssueStatus::Todo);

        expect($issue->fresh()->completed_at)->toBeNull()
            ->and($issue->fresh()->started_at->equalTo($started))->toBeTrue();
    });

    test('an issue that has left the status it was shown in is not moved, to anywhere', function (IssueStatus $to) {
        $issue = Issue::factory()->inProject($this->project)->withStatus(IssueStatus::Todo)->create();
        $original = Issue::factory()->create();
        Issue::query()->whereKey($issue->id)->update(['status' => IssueStatus::InReview]);

        expect(refusal(fn () => app(MoveIssue::class)->handle($this->person, $issue, IssueStatus::Todo, $to, $original)))
            ->toBe(['status' => ["HUB-1 is already in In Review, so it wasn't moved."]])
            ->and($issue->fresh()->status)->toBe(IssueStatus::InReview)
            ->and(IssueStatusChange::query()->count())->toBe(0)
            ->and($issue->outgoingLinks()->count())->toBe(0);
    })->with([IssueStatus::Done, IssueStatus::Duplicate, IssueStatus::Todo]);

    test('moving to the same status changes nothing, Duplicate included', function (IssueStatus $status) {
        $issue = Issue::factory()->inProject($this->project)->withStatus($status)->create();

        app(MoveIssue::class)->handle($this->person, $issue, $status, $status, Issue::factory()->create());

        expect($issue->fresh()->status)->toBe($status)
            ->and(IssueStatusChange::query()->count())->toBe(0)
            ->and($issue->outgoingLinks()->count())->toBe(0);
    })->with([IssueStatus::Todo, IssueStatus::Duplicate]);

    test('an original that would make a loop is refused, and nothing moves', function () {
        $issue = Issue::factory()->inProject($this->project)->create();
        $duplicate = Issue::factory()->inProject($this->project)->create();
        app(LinkIssues::class)->handle($this->person, $duplicate, IssueLinkType::DuplicateOf, $issue);

        expect(refusal(fn () => app(MoveIssue::class)->handle($this->person, $issue, IssueStatus::Triage, IssueStatus::Duplicate, $duplicate)))
            ->toHaveKey('link')
            ->and($issue->fresh()->status)->toBe(IssueStatus::Triage);
    });
});

describe('listing', function () {
    test('moves and other changes are listed together, newest first, with who made them', function () {
        $program = Program::factory()->create();
        $issue = app(CreateIssue::class)->handle($program, $this->project, $this->person, 'Mend the gate');
        $this->travel(1)->minutes();
        app(ChangeIssuePriority::class)->handle($this->person, $issue, IssuePriority::High);
        $this->travel(1)->minutes();
        app(ChangeIssueStatus::class)->handle($program, $issue, IssueStatus::Todo);
        $this->travel(1)->minutes();
        app(ChangeIssueTitle::class)->handle($this->person, $issue, 'Mend the fence');
        app(ChangeIssueTitle::class)->handle($this->person, $issue, 'Mend the wall');

        ['changes' => $changes, 'hasMore' => $hasMore] = app(ListIssueChanges::class)->handle($issue);

        expect($changes->map(fn (IssueStatusChange|IssueChange $change): array => $change instanceof IssueStatusChange
            ? [$change->from_status, $change->to_status]
            : [$change->old_value, $change->new_value])->all())->toBe([
                ['Mend the fence', 'Mend the wall'],
                ['Mend the gate', 'Mend the fence'],
                [IssueStatus::Triage, IssueStatus::Todo],
                ['No priority', 'High'],
                [null, IssueStatus::Triage],
            ])
            ->and($changes->map(fn (IssueStatusChange|IssueChange $change): bool => $change->actor->is($program))->all())
            ->toBe([false, false, true, false, true])
            ->and($hasMore)->toBeFalse();
    });

    test('a move to or from Duplicate is listed above its link, however it was made', function (Closure $mark, Closure $leave) {
        $issue = Issue::factory()->inProject($this->project)->create();
        $original = Issue::factory()->inProject($this->project)->create();
        $listed = fn (): array => app(ListIssueChanges::class)->handle($issue)['changes']
            ->map(fn (IssueStatusChange|IssueChange $change): array => $change instanceof IssueStatusChange
                ? [$change->from_status, $change->to_status]
                : [$change->old_value, $change->new_value])
            ->all();

        $mark->call($this, $issue, $original);
        $marked = [[IssueStatus::Triage, IssueStatus::Duplicate], [null, 'Duplicate of HUB-2']];
        expect($listed())->toBe($marked);

        $this->travel(1)->minutes();
        $leave->call($this, $issue, $original);
        expect($listed())->toBe([[IssueStatus::Duplicate, IssueStatus::Triage], ['Duplicate of HUB-2', null], ...$marked]);
    })->with([
        'the issue page' => [fn (Issue $issue, Issue $original) => app(MoveIssue::class)
            ->handle($this->person, $issue, IssueStatus::Triage, IssueStatus::Duplicate, $original)],
        'triage' => [fn (Issue $issue, Issue $original) => app(TriageIssue::class)
            ->handle($this->person, $issue, IssueStatus::Duplicate, $original)],
        'a link' => [fn (Issue $issue, Issue $original) => app(LinkIssues::class)
            ->handle($this->person, $issue, IssueLinkType::DuplicateOf, $original)],
    ])->with([
        'moved out' => [fn (Issue $issue) => app(MoveIssue::class)
            ->handle($this->person, $issue, IssueStatus::Duplicate, IssueStatus::Triage)],
        'link removed' => [fn (Issue $issue, Issue $original) => app(UnlinkIssues::class)
            ->handle($this->person, $issue, IssueLinkType::DuplicateOf, $original)],
    ]);

    test('a kept link and parent keep their words when the other issue is renamed', function () {
        [$issue, $other] = Issue::factory()->count(2)->inProject($this->project)->create();
        app(LinkIssues::class)->handle($this->person, $issue, IssueLinkType::Blocks, $other);
        app(SetIssueParent::class)->handle($this->person, $issue, $other);

        app(ChangeIssueTitle::class)->handle($this->person, $other, 'Another title');

        expect(keptChanges($issue))->toBe([
            [IssueField::Link, null, 'Blocks HUB-2'],
            [IssueField::Parent, null, 'HUB-2'],
        ]);
    });

    test('edits of the description are listed in their place without their text, but not the one the issue came with', function () {
        $program = Program::factory()->create();
        $issue = app(CreateIssue::class)->handle($this->person, $this->project, $this->person, 'Mend the gate', 'One.');
        $this->travel(1)->minutes();
        app(ChangeIssueDescription::class)->handle($program, $issue, 1, 'Two.');
        $this->travel(1)->minutes();
        app(ChangeIssuePriority::class)->handle($this->person, $issue, IssuePriority::High);
        app(ChangeIssueDescription::class)->handle($this->person, $issue, 2, 'Three.');

        $changes = app(ListIssueChanges::class)->handle($issue)['changes'];

        expect($changes->map(fn (IssueStatusChange|IssueChange|DescriptionVersion $change): string => class_basename($change))->all())
            ->toBe(['IssueChange', 'DescriptionVersion', 'DescriptionVersion', 'IssueStatusChange'])
            ->and($changes->whereInstanceOf(DescriptionVersion::class)->pluck('version')->all())->toBe([3, 2])
            ->and($changes[1]->actor->is($this->person))->toBeTrue()
            ->and($changes[2]->actor->is($program))->toBeTrue()
            ->and($changes[1]->getAttributes())->not->toHaveKey('body');
    });

    test('edits of the description count towards the newest 100', function () {
        $issue = Issue::factory()->inProject($this->project)->create();
        DescriptionVersion::query()->insert(array_map(fn (int $version): array => [
            'issue_id' => $issue->id,
            'version' => $version,
            'actor_type' => 'user',
            'actor_id' => $this->person->id,
            'created_at' => now(),
        ], range(1, 102)));

        ['changes' => $changes, 'hasMore' => $hasMore] = app(ListIssueChanges::class)->handle($issue);

        expect($hasMore)->toBeTrue()
            ->and($changes)->toHaveCount(100)
            ->and($changes->last()->version)->toBe(3);
    });

    test('the newest 100 are listed, and it says when there are more', function () {
        $issue = Issue::factory()->inProject($this->project)->create();
        $rows = fn (int $count): array => array_map(fn (int $number): array => [
            'issue_id' => $issue->id,
            'field' => 'title',
            'new_value' => "Title {$number}",
            'actor_type' => 'user',
            'actor_id' => $this->person->id,
            'created_at' => now(),
        ], range(1, $count));

        IssueChange::query()->insert($rows(100));
        expect(app(ListIssueChanges::class)->handle($issue)['hasMore'])->toBeFalse();

        $this->travel(1)->minutes();
        $issue->recordStatus(IssueStatus::Todo, $this->person);
        ['changes' => $changes, 'hasMore' => $hasMore] = app(ListIssueChanges::class)->handle($issue);

        expect($hasMore)->toBeTrue()
            ->and($changes)->toHaveCount(100)
            ->and($changes->first())->toBeInstanceOf(IssueStatusChange::class)
            ->and($changes->last()->new_value)->toBe('Title 2');
    });
});

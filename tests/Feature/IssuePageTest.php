<?php

use App\Actions\Issues\ChangeIssueDescription;
use App\Actions\Issues\ChangeIssueStatus;
use App\Actions\Issues\ChangeIssueTitle;
use App\Actions\Issues\CreateIssue;
use App\Actions\Issues\LinkIssues;
use App\Actions\Markdown\RenderMarkdown;
use App\Enums\IssueLinkType;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Comment;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\IssueChange;
use App\Models\IssueStatusChange;
use App\Models\Label;
use App\Models\LabelGroup;
use App\Models\Program;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->hub = Project::factory()->create(['name' => 'Hub', 'key' => 'HUB']);
    $this->person = User::factory()->create(['name' => 'Ada Member']);
    $this->issue = Issue::factory()->inProject($this->hub)->create([
        'title' => 'Mend <b>the</b> gate',
        'description' => 'It **sticks**.',
        'reporter_id' => $this->person->id,
    ]);
    $this->actingAs($this->person);
});

function issuePage(string $identifier = 'HUB-1'): Testable
{
    return Livewire::test('pages::issue', ['identifier' => $identifier]);
}

test('the page shows the issue and everything about it, with each choice of the moment ticked', function () {
    $initiative = Initiative::factory()->inProject($this->hub)->create(['name' => 'Garden']);
    $bug = Label::factory()->create(['name' => 'Bug']);
    $this->issue->forceFill(['priority' => IssuePriority::High, 'initiative_id' => $initiative->id])->save();
    $this->issue->labels()->attach($bug);

    $response = $this->get('/issues/hub-1')->assertOk();

    $page = issueDocument($response->getContent());
    expect($page->title)->toBe('HUB-1 Mend <b>the</b> gate - '.config('app.name'))
        ->and(shownTexts($response->getContent(), 'h1'))->toBe(['Mend <b>the</b> gate'])
        ->and(shownTexts($response->getContent(), '.markdown strong'))->toBe(['sticks'])
        ->and(shownTexts($response->getContent(), '[aria-current="true"][role="menuitem"], ui-menu [aria-current="true"]'))
        ->toBe(['Triage', 'High', 'Ada Member', 'Garden', 'Bug'])
        ->and(shownTexts($response->getContent(), 'aside code'))->toBe([$this->issue->branchName()]);

    $response->assertSee('Nobody yet')->assertSee('No comments yet.')->assertDontSee('Sub-issues')->assertDontSee('Blocked by');
});

test('a page with no description says so', function () {
    $issue = Issue::factory()->inProject($this->hub)->create(['description' => null]);

    $this->get("/issues/{$issue->identifier()}")->assertOk()->assertSee('No description.');
});

test('a description too long to format is shown as it was written', function () {
    $description = str_repeat('[', RenderMarkdown::MAX_BYTES).'<script>alert(1)</script> the end';
    $issue = Issue::factory()->inProject($this->hub)->create(['description' => $description]);

    $response = $this->get("/issues/{$issue->identifier()}")->assertOk()->assertSee('This text is too long to format');

    expect(issueDocument($response->getContent())->querySelector('.markdown .as-written')->textContent)->toBe($description);
});

test('an issue that does not exist is a 404', function (string $identifier) {
    $this->get("/issues/{$identifier}")->assertNotFound();
})->with(['HUB-99', 'NOPE-1', 'nonsense', 'HUB-99999999999999999999']);

test('the parent, the sub-issues and each kind of link are listed with their ids and statuses', function () {
    $shed = Project::factory()->create(['key' => 'SHED']);
    $parent = Issue::factory()->inProject($shed)->create(['title' => 'The parent']);
    $this->issue->forceFill(['parent_id' => $parent->id])->save();
    Issue::factory()->inProject($this->hub)->withStatus(IssueStatus::Done)->create(['title' => 'A child', 'parent_id' => $this->issue->id]);
    $blocker = Issue::factory()->inProject($shed)->create(['title' => 'A blocker']);
    app(LinkIssues::class)->handle($this->person, $this->issue, IssueLinkType::BlockedBy, $blocker);

    $page = issuePage();

    expect(shownTexts($page, 'section li'))->toBe([
        'SHED-1 The parent Triage',
        'HUB-2 A child Done',
        'SHED-2 A blocker Triage',
    ])
        ->and(issueDocument($page)->querySelector('section li a')->getAttribute('href'))->toBe(route('issues.show', 'SHED-1'));
    $page->assertSeeInOrder(['Parent', 'Sub-issues', IssueLinkType::BlockedBy->label()]);
});

test('all five kinds of link are shown under their headings, with HTML escaped', function () {
    foreach (IssueLinkType::cases() as $type) {
        $other = Issue::factory()->inProject($this->hub)->create(['title' => "<i>{$type->value}</i>"]);
        app(LinkIssues::class)->handle($this->person, $this->issue, $type, $other);
    }

    $page = issuePage();

    foreach (IssueLinkType::cases() as $type) {
        $page->assertSeeInOrder([$type->label(), "<i>{$type->value}</i>"]);
    }
    expect(shownTexts($page, 'section li'))->toHaveCount(5)
        ->and(issueDocument($page)->querySelectorAll('section li i'))->toHaveCount(0);
});

test('the branch name follows a new title', function () {
    $page = issuePage()->call('editTitle')->set('title', 'Oil the hinge')->call('saveTitle');

    expect(shownTexts($page, 'aside code'))->toBe(['feature/hub-1-oil-the-hinge']);
});

test('formatted text is left alone when a field changes, and replaced when the text changes', function () {
    $key = function (Testable $page): string {
        $wrapper = issueDocument($page)->querySelector('.markdown')->parentElement;
        expect($wrapper->hasAttribute('wire:ignore'))->toBeTrue();

        return $wrapper->getAttribute('wire:key');
    };
    $page = issuePage();
    $before = $key($page);

    expect($key($page->call('setPriority', 1)))->toBe($before);

    app(ChangeIssueDescription::class)->handle($this->person, $this->issue, (int) $this->issue->descriptionVersions()->max('version'), 'It is **loose**.');

    expect($key($page->call('setPriority', 2)))->not->toBe($before)
        ->and(shownTexts($page, '.markdown strong'))->toBe(['loose']);
});

test('whoever last moved it to In Progress is shown, with a heading for whether they are still on it', function () {
    $program = Program::factory()->create(['name' => 'Robin Robot']);
    app(ChangeIssueStatus::class)->handle($program, $this->issue, IssueStatus::InProgress);

    issuePage()->assertSeeInOrder(['Working on it', 'Robin Robot', 'Program'])->assertDontSee('Last worked on by');

    app(ChangeIssueStatus::class)->handle($this->person, $this->issue, IssueStatus::Done);

    issuePage()->assertSeeInOrder(['Last worked on by', 'Robin Robot'])->assertDontSee('Working on it');
});

describe('title', function () {
    test('a new title is saved and shown, and the focus goes in and out of the field', function () {
        $page = issuePage()->call('editTitle')->assertSet('title', 'Mend <b>the</b> gate');
        $page->assertJs("document.getElementById('issue-title')?.focus()");
        expect(issueDocument($page)->querySelector('#issue-title'))->not->toBeNull();

        $page->set('title', ' Mend the fence ')->call('saveTitle')->assertHasNoErrors()->assertSet('editingTitle', false);

        $page->assertJs("document.getElementById('edit-title')?.focus()");
        expectToast($page, 'Title changed.');
        expect(shownTexts($page, 'h1'))->toBe(['Mend the fence'])
            ->and(issueDocument($page)->querySelector('#edit-title'))->not->toBeNull()
            ->and($this->issue->fresh()->title)->toBe('Mend the fence')
            ->and(IssueChange::query()->sole()->actor->is($this->person))->toBeTrue();
    });

    test("the browser tab's title follows a new title, given to the script as text", function () {
        $title = '</title><script>alert("1")</script> \' + x';

        $page = issuePage()->call('editTitle')->set('title', $title)->call('saveTitle')->assertHasNoErrors();

        $reloaded = issueDocument($this->get('/issues/HUB-1')->assertOk()->getContent())->title;
        expect($reloaded)->toContain($title);
        $page->assertJs('(title) => { document.title = title }', $reloaded);
    });

    test('cancelling leaves the title, and saving with nothing being edited does nothing', function () {
        issuePage()->call('editTitle')->set('title', 'Other')->call('cancelTitle')->assertSet('editingTitle', false)
            ->set('title', 'Other')->call('saveTitle');

        expect($this->issue->fresh()->title)->toBe('Mend <b>the</b> gate');
    });

    test('a blank title is refused and the field stays open', function () {
        issuePage()->call('editTitle')->set('title', '  ')->call('saveTitle')
            ->assertHasErrors('title')->assertSet('editingTitle', true);

        expect($this->issue->fresh()->title)->toBe('Mend <b>the</b> gate');
    });
});

describe('editing the description', function () {
    test('the editor takes its place while editing, and the focus goes in and out of the box', function () {
        $page = issuePage();
        expect(shownTexts($page, '#edit-description'))->toBe(['Edit description']);

        $page->call('editDescription')->assertJs("document.getElementById('description-text')?.focus()");
        expect(issueDocument($page)->querySelector('#description-text'))->not->toBeNull()
            ->and(issueDocument($page)->querySelector('#edit-description'))->toBeNull();

        app(ChangeIssueDescription::class)->handle($this->person, $this->issue, 0, 'It is **loose**.');
        $page->dispatch('description-closed')->assertJs("document.getElementById('edit-description')?.focus()");
        expect(issueDocument($page)->querySelector('#description-text'))->toBeNull()
            ->and(shownTexts($page, '.markdown strong'))->toBe(['loose']);
    });

    test('an issue with no description can be given one', function () {
        $issue = Issue::factory()->inProject($this->hub)->create(['description' => null]);

        expect(shownTexts(issuePage($issue->identifier()), '#edit-description'))->toBe(['Add a description']);
    });

    test('changing a field leaves the editor there as it was', function () {
        $page = issuePage()->call('editDescription');
        $editor = fn (): string => issueDocument($page)->querySelector('[wire\:key="description-editor"], [wire\:name="description-editor"]')->getAttribute('wire:id');
        $before = $editor();

        $page->call('setPriority', 1)->assertSet('editingDescription', true);

        expect($editor())->toBe($before)
            ->and($this->issue->fresh()->priority)->toBe(IssuePriority::Urgent);
    });

    test('an edit is listed among the changes', function () {
        $program = Program::factory()->create(['name' => 'Robin Robot']);
        $issue = app(CreateIssue::class)->handle($this->person, $this->hub, $this->person, 'Oil the hinge', 'Secret text.');
        app(ChangeIssueDescription::class)->handle($program, $issue, 1, 'Other text.');

        $page = issuePage($issue->identifier())->call('toggleChanges');

        expect(implode(' | ', shownTexts($page, 'section li')))
            ->toContain('Robin Robot Program edited the description (version 2)')
            ->not->toContain('version 1')
            ->not->toContain('Secret text.');
    });
});

describe('fields', function () {
    test('each field is changed as the person signed in, with a toast', function () {
        $rae = User::factory()->create(['name' => 'Rae Reporter']);
        $initiative = Initiative::factory()->inProject($this->hub)->create(['name' => 'Garden']);
        $page = issuePage();

        expectToast($page->call('setPriority', 1), 'Priority changed to Urgent.');
        expectToast($page->call('setReporter', $rae->id), 'Reporter changed to Rae Reporter.');
        expectToast($page->call('setInitiative', $initiative->id), 'Moved to the initiative Garden.');

        $issue = $this->issue->fresh();
        expect([$issue->priority, $issue->reporter_id, $issue->initiative_id])->toBe([IssuePriority::Urgent, $rae->id, $initiative->id])
            ->and(shownTexts($page, 'ui-menu [aria-current="true"]'))->toBe(['Triage', 'Urgent', 'Rae Reporter', 'Garden'])
            ->and(IssueChange::query()->get()->every(fn (IssueChange $change): bool => $change->actor->is($this->person)))->toBeTrue();

        expectToast($page->call('clearInitiative'), 'Taken out of its initiative.');
        expect($this->issue->fresh()->initiative_id)->toBeNull();
    });

    test('the current choice again changes nothing and gives no toast', function () {
        issuePage()
            ->call('setPriority', 0)
            ->call('setReporter', $this->person->id)
            ->call('clearInitiative')
            ->call('move', 'triage', 'triage')
            ->assertNotDispatched('toast-show');

        expect(IssueChange::query()->count() + IssueStatusChange::query()->count())->toBe(0);
    });

    test("only the project's own initiatives are offered", function () {
        Initiative::factory()->inProject($this->hub)->create(['name' => 'Garden']);
        Initiative::factory()->create(['name' => 'Elsewhere']);

        issuePage()->assertSee('Garden')->assertDontSee('Elsewhere');
    });

    test('labels are added, swapped within a pick-one group, and removed', function () {
        $type = LabelGroup::factory()->pickOne()->create(['name' => 'Type']);
        $bug = Label::factory()->inGroup($type)->create(['name' => 'Bug']);
        $feature = Label::factory()->inGroup($type)->create(['name' => 'Feature']);
        $loose = Label::factory()->create(['name' => 'Loose']);
        $this->issue->labels()->attach($bug);
        $page = issuePage()->assertSeeInOrder(['Type', 'Bug', 'Feature', 'Other', 'Loose']);

        expectToast($page->call('addLabel', $feature->id), 'Label Feature added.');
        $page->call('addLabel', $loose->id)->call('addLabel', $loose->id);
        expect($this->issue->labels()->pluck('name')->all())->toEqualCanonicalizing(['Feature', 'Loose']);

        expectToast($page->call('removeLabel', $loose->id), 'Label Loose removed.');
        $page->call('removeLabel', $loose->id);
        expect($this->issue->labels()->pluck('name')->all())->toBe(['Feature'])
            ->and(IssueChange::query()->count())->toBe(4);
    });

    test('a retired label is offered only while the issue has it, to take off', function () {
        $old = Label::factory()->retired()->create(['name' => 'Old']);
        Label::factory()->retired()->create(['name' => 'Older']);
        $this->issue->labels()->attach($old);

        $page = issuePage()->assertSee('Old (retired)')->assertDontSee('Older');
        $page->call('removeLabel', $old->id)->assertDontSee('Old (retired)')->call('addLabel', $old->id);

        expect($this->issue->labels()->count())->toBe(0);
    });
});

describe('status', function () {
    test('choosing a status moves the issue, says so, and refreshes the sidebar', function () {
        $page = issuePage()->call('move', 'triage', 'in_progress')->assertDispatched('triage-changed');

        expectToast($page, 'HUB-1 moved to In Progress.');
        expect($this->issue->fresh()->status)->toBe(IssueStatus::InProgress)
            ->and(IssueStatusChange::query()->sole()->actor->is($this->person))->toBeTrue();
        $page->assertSeeInOrder(['Working on it', 'Ada Member']);
    });

    test('an out-of-date page moves nothing, says why, and shows the status it has', function () {
        $page = issuePage();
        Issue::query()->whereKey($this->issue->id)->update(['status' => IssueStatus::Done]);

        $page->call('move', 'triage', 'todo');

        expectToast($page, "HUB-1 is already in Done, so it wasn't moved.");
        expect($this->issue->fresh()->status)->toBe(IssueStatus::Done)
            ->and(shownTexts($page, 'ui-menu [aria-current="true"]')[0])->toBe('Done');
    });

    test('Duplicate opens the box, needs an original from the results, and links it', function () {
        $original = Issue::factory()->inProject($this->hub)->create(['title' => 'Oil the hinge']);
        $other = Issue::factory()->inProject($this->hub)->create(['title' => 'Something else']);

        $page = issuePage()->call('move', 'triage', 'duplicate');
        expect($this->issue->fresh()->status)->toBe(IssueStatus::Triage);

        $page->call('markDuplicate')->assertHasErrors('originalId')
            ->set('search', $original->identifier())->assertSee('Oil the hinge')
            ->set('search', 'hinge')
            ->set('originalId', (string) $other->id)->call('markDuplicate')->assertHasErrors('originalId')
            ->set('originalId', (string) $original->id)->call('markDuplicate')->assertHasNoErrors()
            ->assertSet('duplicateFrom', null)
            ->assertSet('search', '');

        expect($this->issue->fresh()->status)->toBe(IssueStatus::Duplicate)
            ->and($this->issue->fresh()->issuesLinkedAs(IssueLinkType::DuplicateOf)->modelKeys())->toBe([$original->id]);
        $page->assertSeeInOrder([IssueLinkType::DuplicateOf->label(), 'Oil the hinge']);

        expectToast($page->call('move', 'duplicate', 'todo'), 'HUB-1 moved to Todo, and is no longer linked as a duplicate.');
        expect($this->issue->outgoingLinks()->count())->toBe(0);
    });

    test('an original that would make a loop is refused in the box', function () {
        $duplicate = Issue::factory()->inProject($this->hub)->create(['title' => 'Oil the hinge']);
        app(LinkIssues::class)->handle($this->person, $duplicate, IssueLinkType::DuplicateOf, $this->issue);

        issuePage()->call('move', 'triage', 'duplicate')->set('search', 'hinge')->set('originalId', (string) $duplicate->id)
            ->call('markDuplicate')->assertHasErrors('link')->assertSet('duplicateFrom', 'triage');

        expect($this->issue->fresh()->status)->toBe(IssueStatus::Triage);
    });

    test('the box opened on a page now out of date moves nothing', function () {
        $original = Issue::factory()->inProject($this->hub)->create(['title' => 'Oil the hinge']);
        $page = issuePage()->call('move', 'triage', 'duplicate')->set('search', 'hinge')->set('originalId', (string) $original->id);
        Issue::query()->whereKey($this->issue->id)->update(['status' => IssueStatus::Done]);

        $page->call('markDuplicate')->assertSet('duplicateFrom', null);

        expectToast($page, "HUB-1 is already in Done, so it wasn't moved.");
        expect($this->issue->fresh()->status)->toBe(IssueStatus::Done);
    });
});

describe('forged requests', function () {
    test('arguments that are not one of the choices change nothing', function (mixed $value) {
        $page = issuePage();

        foreach (['setPriority', 'setReporter', 'setInitiative', 'addLabel', 'removeLabel'] as $method) {
            $page->call($method, $value)->assertOk();
        }

        $page->call('move', $value, $value)->assertOk()->call('move', 'triage', $value)->assertOk()->call('move', $value, 'todo')->assertOk();

        expect(IssueChange::query()->count() + IssueStatusChange::query()->count())->toBe(0)
            ->and($this->issue->fresh()->only(['status', 'priority', 'reporter_id', 'initiative_id']))
            ->toBe($this->issue->only(['status', 'priority', 'reporter_id', 'initiative_id']));
    })->with([
        'nothing' => [null],
        'an array' => [['id' => 1]],
        'nested arrays' => [[[['todo']]]],
        'text' => ["todo\0"],
        'a number as text' => ['1'],
        'a fraction' => [1.5],
        'true' => [true],
        'a number of nothing' => [999_999],
        'a negative number' => [-1],
        'more than the database holds' => ['99999999999999999999'],
    ]);

    test('missing arguments change nothing', function () {
        $page = issuePage();

        foreach (['move', 'markDuplicate', 'setPriority', 'setReporter', 'setInitiative', 'addLabel', 'removeLabel'] as $method) {
            $page->call($method)->assertOk();
        }

        expect(IssueChange::query()->count() + IssueStatusChange::query()->count())->toBe(0);
    });

    test("another project's initiative and a retired label change nothing", function () {
        $elsewhere = Initiative::factory()->create();
        $retired = Label::factory()->retired()->create();

        issuePage()->call('setInitiative', $elsewhere->id)->call('addLabel', $retired->id)->assertNotDispatched('toast-show');

        expect($this->issue->fresh()->initiative_id)->toBeNull()
            ->and($this->issue->labels()->count())->toBe(0);
    });

    test('wrong types and keys for what is typed are cleaned away', function (array $updates) {
        $page = issuePage()->call('editTitle')->call('move', 'triage', 'duplicate');

        $page->update(updates: $updates)->assertOk();
        $page->call('saveTitle')->assertOk()->call('markDuplicate')->assertOk();

        expect($this->issue->fresh()->title)->toBe('Mend <b>the</b> gate')
            ->and($this->issue->fresh()->status)->toBe(IssueStatus::Triage);
    })->with([
        'arrays' => [['title' => ['a'], 'search' => [['b']], 'originalId' => ['c' => 1]]],
        'null' => [['title' => null, 'search' => null, 'originalId' => null]],
        'numbers' => [['title' => 5, 'search' => 1.5, 'originalId' => true]],
        'a key below each' => [['title.0' => 'a', 'search.x.y' => 'b', 'originalId.0' => 1]],
        'a value and a key below it' => [['title' => ['a'], 'title.0.b' => 'c', 'search' => 'x', 'search.0' => 'y']],
        'a key below it and a value' => [['title.0' => 'c', 'title' => ['a' => null], 'originalId.0' => 'y', 'originalId' => []]],
    ]);

    test('wrong types and keys for a comment add nothing', function (array $updates) {
        Livewire::test('issue-comments', ['issue' => $this->issue])
            ->update(updates: $updates)->assertOk()
            ->assertSet('body', '')
            ->call('add')->assertHasErrors('body');

        expect(Comment::query()->count())->toBe(0);
    })->with([
        'an array' => [['body' => ['a']]],
        'null' => [['body' => null]],
        'a number' => [['body' => 5]],
        'a key below it' => [['body.0' => 'a']],
        'a value and a key below it' => [['body' => 'a', 'body.0' => 'b']],
        'two keys below it' => [['body.0' => 'a', 'body.0.b' => 'c']],
    ]);

    test('a page of comments that is not a number leaves the page', function (mixed $page) {
        Comment::factory()->count(51)->for($this->issue)->by($this->person)->create();

        Livewire::test('issue-comments', ['issue' => $this->issue])
            ->call('gotoPage', $page)->assertOk()->assertSet('page', null);
    })->with([null, 'x', [[1]], 0, -1, 1.5, '1']);
});

describe('comments', function () {
    test('a comment is added as the person signed in, and the box emptied', function () {
        $page = Livewire::test('issue-comments', ['issue' => $this->issue])
            ->set('body', "It **squeaks**.\0")->call('add')->assertHasNoErrors()->assertSet('body', '');

        $comment = Comment::query()->sole();
        expect($comment->body)->toBe('It **squeaks**.')
            ->and($comment->actor->is($this->person))->toBeTrue()
            ->and(shownTexts($page, 'li .markdown strong'))->toBe(['squeaks'])
            ->and(shownTexts($page, 'li time'))->toHaveCount(1);
    });

    test('a blank comment is refused, and what was typed is kept', function (string $body) {
        Livewire::test('issue-comments', ['issue' => $this->issue])
            ->set('body', $body)->call('add')->assertHasErrors('body')->assertSee("A comment can't be blank.")
            ->assertSet('body', $body);

        expect(Comment::query()->count())->toBe(0);
    })->with(['nothing' => [''], 'white space' => [" \n "]]);

    test('the second press of a double click adds nothing and says nothing, and a later press is refused', function () {
        $this->freezeTime();
        $page = Livewire::test('issue-comments', ['issue' => $this->issue])->set('body', 'Once')->call('add');

        $this->travel(900)->milliseconds();
        $page->call('add')->assertHasNoErrors()->assertDontSee("A comment can't be blank.")
            ->assertJs("document.getElementById('comment-body')?.focus()");

        $this->travel(200)->milliseconds();
        $page->call('add')->assertHasErrors('body')->assertSee("A comment can't be blank.");

        expect(Comment::query()->count())->toBe(1);
    });

    test('a different comment straight after another is added, and white space is refused', function () {
        $this->freezeTime();

        Livewire::test('issue-comments', ['issue' => $this->issue])
            ->set('body', 'First')->call('add')
            ->set('body', 'Second')->call('add')->assertHasNoErrors()
            ->set('body', ' ')->call('add')->assertHasErrors('body');

        expect(Comment::query()->orderBy('id')->pluck('body')->all())->toBe(['First', 'Second']);
    });

    test("a program's comment has a badge, and its HTML is shown as text", function () {
        Comment::factory()->for($this->issue)->by(Program::factory()->create(['name' => 'Robin Robot']))->create(['body' => '<script>alert(1)</script>']);

        $page = Livewire::test('issue-comments', ['issue' => $this->issue])->assertSeeInOrder(['Robin Robot', 'Program', '<script>alert(1)</script>']);

        expect(issueDocument($page)->querySelectorAll('li script'))->toHaveCount(0);
    });

    test('the newest page is shown first, oldest comment at the top, and the others can be reached', function () {
        foreach (range(1, 52) as $number) {
            Comment::factory()->for($this->issue)->by($this->person)->create(['body' => "Comment {$number}."]);
        }

        $page = Livewire::test('issue-comments', ['issue' => $this->issue]);
        expect(shownTexts($page, 'li .markdown'))->toBe(['Comment 51.', 'Comment 52.']);

        $page->call('previousPage');
        expect(shownTexts($page, 'li .markdown'))->toHaveCount(50)
            ->and(shownTexts($page, 'li .markdown')[0])->toBe('Comment 1.');

        $page->call('nextPage');
        expect(shownTexts($page, 'li .markdown'))->toBe(['Comment 51.', 'Comment 52.']);

        $page->call('gotoPage', 99);
        expect(shownTexts($page, 'li .markdown'))->toBe(['Comment 51.', 'Comment 52.']);

        $page->call('gotoPage', 1)->set('body', 'New.')->call('add');
        expect(shownTexts($page, 'li .markdown'))->toBe(['Comment 51.', 'Comment 52.', 'New.']);
    });

    test('the newest comments are formatted up to the limit for a page, and one too long takes up none of it', function () {
        $add = fn (string $body) => Comment::factory()->for($this->issue)->by($this->person)->create(['body' => $body]);
        $add('**Oldest**');
        foreach (range(1, 10) as $ignored) {
            $add(str_pad('**Long**', RenderMarkdown::MAX_BYTES, ' word'));
        }
        $add(str_pad('**Too long**', RenderMarkdown::MAX_BYTES + 1, ' word'));

        $page = Livewire::test('issue-comments', ['issue' => $this->issue]);

        expect(shownTexts($page, 'li .markdown strong'))->toBe(array_fill(0, 10, 'Long'))
            ->and(shownTexts($page, 'li:first-child .as-written'))->toBe(['**Oldest**'])
            ->and(shownTexts($page, 'li:first-child .markdown p')[0])->toContain("There's too much text on this page")
            ->and(shownTexts($page, 'li:last-child .markdown p')[0])->toContain('This text is too long to format');
    });
});

describe('changes', function () {
    test('they are read and shown only once opened', function () {
        $program = Program::factory()->create(['name' => 'Robin Robot']);
        $garden = Initiative::factory()->inProject($this->hub)->create(['name' => 'Garden']);
        $label = Label::factory()->create(['name' => 'Bug']);
        $issue = app(CreateIssue::class)->handle($program, $this->hub, $this->person, 'Oil the hinge');
        $page = issuePage($issue->identifier())->call('setInitiative', $garden->id)->call('addLabel', $label->id)->call('removeLabel', $label->id)
            ->call('move', 'triage', 'todo')->assertDontSee('created it in');

        $page->call('toggleChanges');

        expect(implode(' | ', shownTexts($page, 'section li')))
            ->toContain('Ada Member moved it from Triage to Todo')
            ->toContain('Ada Member changed the initiative from “none” to “Garden”')
            ->toContain('Ada Member added the label “Bug”')
            ->toContain('Ada Member removed the label “Bug”')
            ->toContain('Robin Robot Program created it in Triage')
            ->and(issueDocument($page)->querySelector('#toggle-changes')->getAttribute('aria-expanded'))->toBe('true');

        $page->call('toggleChanges')->assertDontSee('created it in');
    });

    test('an issue with none says so', function () {
        issuePage()->call('toggleChanges')->assertSee('No changes yet.');
    });
});

test('the number of queries does not grow with the comments, links, sub-issues, labels or changes', function () {
    $add = function (int $count): void {
        foreach (range(1, $count) as $number) {
            Comment::factory()->for($this->issue)->by(User::factory()->create())->create();
            Comment::factory()->for($this->issue)->by(Program::factory()->create())->create();
            Issue::factory()->create(['parent_id' => $this->issue->id]);
            app(LinkIssues::class)->handle($this->person, $this->issue, IssueLinkType::Related, Issue::factory()->create());
            $this->issue->labels()->attach(Label::factory()->inGroup(LabelGroup::factory()->create())->create());

            foreach ([User::factory()->create(), Program::factory()->create()] as $actor) {
                app(ChangeIssueTitle::class)->handle($actor, $this->issue, "Title {$number} of {$count} by {$actor->name}");
                $this->issue->recordStatus(IssueStatus::Todo, $actor);
                $this->issue->recordDescription("Text {$number} of {$count} by {$actor->name}", $actor);
            }
        }
    };
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        issuePage()->call('toggleChanges');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $add(2);
    $withTwo = $queries();
    $add(18);

    expect($withTwo)->toBeGreaterThan(0)
        ->and($queries())->toBe($withTwo)
        ->and([IssueChange::query()->count(), IssueStatusChange::query()->count()])->toBe([40, 40]);
});

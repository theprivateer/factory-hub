<?php

use App\Actions\Issues\ChangeIssueDescription;
use App\Actions\Issues\ChangeIssueStatus;
use App\Actions\Issues\ChangeIssueTitle;
use App\Actions\Issues\CreateIssue;
use App\Actions\Issues\LinkIssues;
use App\Actions\Issues\SetIssueParent;
use App\Actions\Markdown\RenderMarkdown;
use App\Enums\IssueLinkType;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Enums\PullRequestState;
use App\Models\Comment;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\IssueChange;
use App\Models\IssueStatusChange;
use App\Models\Label;
use App\Models\LabelGroup;
use App\Models\Program;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\Upload;
use App\Models\User;
use Dom\Element;
use Illuminate\Database\Events\QueryExecuted;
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

test('an image uploaded into the description shows on the page', function () {
    $upload = Upload::factory()->create(['name' => 'gate.png']);
    $issue = Issue::factory()->inProject($this->hub)->create(['description' => "Before:\n\n{$upload->markdown()}"]);

    $response = $this->get("/issues/{$issue->identifier()}")->assertOk();

    $image = issueDocument($response->getContent())->querySelector('.markdown img');
    expect($image?->getAttribute('src'))->toBe("/uploads/{$upload->id}")
        ->and($image?->getAttribute('alt'))->toBe('gate.png');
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

test('pull requests are listed after the links and before the comments, oldest first, each with its state', function () {
    app(LinkIssues::class)->handle($this->person, $this->issue, IssueLinkType::Related, Issue::factory()->inProject($this->hub)->create(['title' => 'Other']));
    foreach (PullRequestState::cases() as $index => $state) {
        $this->issue->pullRequests()->attach(PullRequest::factory()->create([
            'number' => $index + 1,
            'title' => "A {$state->value} one",
            'url' => "https://github.example.com/example/demo/pull/{$index}",
            'state' => $state,
        ]));
    }

    $page = issuePage();

    expect(shownTexts($page, 'section li'))->toBe([
        'HUB-2 Other Triage',
        'example/demo#1 A draft one Draft',
        'example/demo#2 A open one Open',
        'example/demo#3 A merged one Merged',
        'example/demo#4 A closed one Closed',
    ]);
    $link = issueDocument($page)->querySelectorAll('section li a')->item(1);
    expect($link->getAttribute('href'))->toBe('https://github.example.com/example/demo/pull/0')
        ->and($link->hasAttribute('target'))->toBeFalse()
        ->and($link->hasAttribute('wire:navigate'))->toBeFalse();
    $page->assertSeeInOrder([IssueLinkType::Related->label(), 'Pull requests', 'No comments yet.']);
});

test('a pull request that says it fixes the issue says so before its state', function () {
    $this->issue->pullRequests()->attach(PullRequest::factory()->create(['number' => 1, 'title' => 'One', 'state' => PullRequestState::Merged]), ['fixes' => true]);
    $this->issue->pullRequests()->attach(PullRequest::factory()->create(['number' => 2, 'title' => 'Two', 'state' => PullRequestState::Merged]));

    expect(shownTexts(issuePage(), 'section li'))->toBe(['example/demo#1 One Fixes · Merged', 'example/demo#2 Two Merged']);
});

test('an issue GitHub closed says so in its changes, and still says who last worked on it', function () {
    app(ChangeIssueStatus::class)->handle($this->person, $this->issue, IssueStatus::InProgress);
    app(ChangeIssueStatus::class)->handle(Program::gitHub(), $this->issue, IssueStatus::Done);

    $page = issuePage()->assertSeeInOrder(['Last worked on by', 'Ada Member'])->call('toggleChanges');

    expect(implode(' | ', shownTexts($page, 'section li')))->toContain('GitHub Program moved it from In Progress to Done');
});

test("a pull request's text is shown as text", function () {
    $this->issue->pullRequests()->attach(PullRequest::factory()->create([
        'repository_name' => 'example/<i>demo</i>',
        'title' => '<img src=x onerror=alert(1)>',
        'url' => 'https://github.example.com/a"><script>alert(2)</script>',
    ]));

    $page = issueDocument(issuePage());

    expect($page->querySelectorAll('section img, section i, section script'))->toHaveCount(0)
        ->and($page->querySelector('section li a')->textContent)->toContain('<img src=x onerror=alert(1)>')
        ->and($page->querySelector('section li a')->getAttribute('href'))->toBe('https://github.example.com/a"><script>alert(2)</script>');
});

test('with no pull requests there is no section for them', function () {
    issuePage()->assertDontSee('Pull requests');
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

    test('a reporter who has been removed is refused with a message, and leaves the menu', function (bool $asItIsSaved, string $message) {
        $rae = User::factory()->create(['name' => 'Rae Reporter']);
        $page = issuePage()->assertSee('Rae Reporter');
        $removed = false;

        if ($asItIsSaved) {
            DB::listen(function (QueryExecuted $query) use ($rae, &$removed): void {
                if (! $removed && str_contains($query->sql, 'from "users" order by "name"')) {
                    $removed = true;
                    $rae->delete();
                }
            });
        } else {
            $rae->delete();
        }

        expectToast($page->call('setReporter', $rae->id), $message);
        expect($this->issue->fresh()->reporter_id)->toBe($this->person->id)
            ->and(IssueChange::query()->count())->toBe(0)
            ->and(shownTexts($page, "[wire\\:click='setReporter({$rae->id})']"))->toBe([]);
    })->with([
        'before the choice' => [false, "That person isn't in Hub any more. Choose another reporter."],
        'as it is saved' => [true, "Rae Reporter isn't in Hub any more. Choose another reporter."],
    ]);

    test('the current choice again changes nothing and gives no toast', function () {
        issuePage()
            ->call('setPriority', 0)
            ->call('setReporter', $this->person->id)
            ->call('clearInitiative')
            ->call('move', 'triage', 'triage')
            ->assertNotDispatched('toast-show');

        expect(IssueChange::query()->count() + IssueStatusChange::query()->count())->toBe(0);
    });

    test('the initiative can be opened when there is one', function () {
        $garden = Initiative::factory()->inProject($this->hub)->create();
        $link = fn (Testable $page) => issueDocument($page)->querySelector('#open-initiative');
        $page = issuePage();

        expect($link($page))->toBeNull()
            ->and($link($page->call('setInitiative', $garden->id))->getAttribute('href'))->toBe(route('initiatives.show', $garden))
            ->and($link($page->call('clearInitiative')))->toBeNull();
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

/**
 * Press "Add a link" on the page as it was last shown, sending what its button sends.
 */
function openLinkBox(Testable $page): Testable
{
    preg_match_all("/'(\w+)'/", issueDocument($page)->querySelector('#add-link')->getAttribute('wire:click'), $sent);

    return $page->call('openLink', ...$sent[1]);
}

/**
 * Choose a kind and an issue in the link box, leaving "Add link" to press.
 */
function fillLinkBox(Testable $page, IssueLinkType $type, Issue $other, ?string $search = null): Testable
{
    return openLinkBox($page)->call('chooseLinkType', $type->value)
        ->set('search', $search ?? $other->identifier())->set('originalId', (string) $other->id);
}

describe('links', function () {
    beforeEach(function () {
        $this->other = Issue::factory()->inProject($this->hub)->withStatus(IssueStatus::InProgress)->create(['title' => 'Oil the hinge']);
        $this->third = Issue::factory()->inProject($this->hub)->withStatus(IssueStatus::Todo)->create(['title' => 'Paint the fence']);
        $this->link = fn (Issue $issue, IssueLinkType $type, Issue $other) => app(LinkIssues::class)->handle($this->person, $issue, $type, $other);
    });

    test('each kind can be added, found by id or title, and is then listed', function (IssueLinkType $type, string $toast, string $search) {
        $page = fillLinkBox(issuePage(), $type, $this->other, $search)->assertSee('HUB-2 Oil the hinge');

        $page->call('addLink')->assertHasNoErrors()->assertDispatched('modal-close')->assertSet('box', null);

        expectToast($page, $toast);
        in_array($type, [IssueLinkType::DuplicateOf, IssueLinkType::DuplicatedBy], true)
            ? $page->assertDispatched('triage-changed')
            : $page->assertNotDispatched('triage-changed');
        expect(shownTexts($page, 'section h2')[0])->toBe($type->label())
            ->and(shownTexts($page, 'section li')[0])->toStartWith('HUB-2 Oil the hinge')
            ->and($this->issue->fresh()->issuesLinkedAs($type)->modelKeys())->toBe([$this->other->id])
            ->and(IssueChange::query()->get()->every(fn (IssueChange $change): bool => $change->actor->is($this->person)))->toBeTrue()
            ->and(IssueChange::query()->count())->toBe(2);
    })->with([
        [IssueLinkType::Related, 'Link to HUB-2 added.'],
        [IssueLinkType::Blocks, 'Link to HUB-2 added.'],
        [IssueLinkType::BlockedBy, 'Link to HUB-2 added.'],
        [IssueLinkType::DuplicateOf, 'HUB-1 moved to Duplicate.'],
        [IssueLinkType::DuplicatedBy, 'HUB-2 moved from In Progress to Duplicate.'],
    ])->with(['by id' => 'hub-2', 'by title' => 'the hinge']);

    test('the box starts empty on the kind, which is a menu, and says what a duplicate link will do', function () {
        $page = openLinkBox(issuePage())->assertDispatched('modal-show')->assertSet('linkType', IssueLinkType::Related);
        expect(issueDocument($page)->querySelector('#link-kind')->hasAttribute('autofocus'))->toBeTrue()
            ->and(issueDocument($page)->querySelector('#link-note')->getAttribute('aria-live'))->toBe('polite')
            ->and(shownTexts($page, '#link-note'))->toBe(['']);

        expect(shownTexts($page->call('chooseLinkType', 'duplicate_of'), '#link-note'))->toBe(['HUB-1 will move to Duplicate.'])
            ->and(shownTexts($page->call('chooseLinkType', 'duplicated_by'), '#link-note'))
            ->toBe(["The issue you choose will move to Duplicate. If it's already a duplicate, this replaces its original."])
            ->and(shownTexts($page->call('chooseLinkType', 'blocks'), '#link-note'))->toBe(['']);
    });

    test('changing the kind keeps the search and the choice', function () {
        fillLinkBox(issuePage(), IssueLinkType::Blocks, $this->other)->call('chooseLinkType', 'related')
            ->assertSet('search', 'HUB-2')->assertSet('originalId', (string) $this->other->id)
            ->call('addLink')->assertHasNoErrors();

        expect($this->issue->fresh()->issuesLinkedAs(IssueLinkType::Related)->modelKeys())->toBe([$this->other->id]);
    });

    test("this issue's original is replaced, and both are named before and after", function () {
        ($this->link)($this->issue, IssueLinkType::DuplicateOf, $this->other);

        $page = fillLinkBox(issuePage(), IssueLinkType::DuplicateOf, $this->third);
        expect(shownTexts($page, '#link-note'))->toBe(['HUB-1 is a duplicate of HUB-2. This replaces that link.']);

        expectToast($page->call('addLink')->assertDispatched('triage-changed'), 'HUB-1 is now a duplicate of HUB-3, not HUB-2.');
        expect($this->issue->fresh()->issuesLinkedAs(IssueLinkType::DuplicateOf)->modelKeys())->toBe([$this->third->id]);
    });

    test("another issue's original is shown in the results and replaced", function () {
        ($this->link)($this->other, IssueLinkType::DuplicateOf, $this->third);

        $page = fillLinkBox(issuePage(), IssueLinkType::DuplicatedBy, $this->other)->assertSee('Duplicate of HUB-3');
        expectToast($page->call('addLink'), 'HUB-2 is now a duplicate of HUB-1, not HUB-3.');

        expect($this->other->fresh()->issuesLinkedAs(IssueLinkType::DuplicateOf)->modelKeys())->toBe([$this->issue->id]);
        fillLinkBox($page, IssueLinkType::Blocks, $this->other)->assertDontSee('Duplicate of HUB-1');
    });

    test('nothing chosen, or an issue not in the results, is refused in the box', function (string $search) {
        openLinkBox(issuePage())->set('search', $search)->set('originalId', (string) $this->other->id)
            ->call('addLink')->assertHasErrors('originalId')->assertSee('Say which issue to link.')
            ->assertSet('box', 'link')->assertSet('search', $search)->assertNotDispatched('modal-close');

        expect(IssueChange::query()->count())->toBe(0);
    })->with(['nothing found' => '', 'another found' => 'fence']);

    test("this issue's own id is said to be this issue", function (string $open, string $search) {
        issuePage()->call($open, 'triage')->set('search', $search)->assertSee('HUB-1 is this issue.')->assertDontSee('No issues match.')
            ->set('search', 'HUB-99')->assertSee('No issues match.');
    })->with(['openLink', 'openParent'])->with(['HUB-1', ' hub-1 ']);

    test('a link already there, one added meanwhile included, is refused in the box', function (IssueLinkType $type) {
        $page = fillLinkBox(issuePage(), $type, $this->other);
        ($this->link)($this->other, $type->inverse(), $this->issue);
        $kept = IssueChange::query()->count();

        $page->call('addLink')->assertHasErrors('link')->assertSee("HUB-1 already has that link: {$type->label()} HUB-2.")
            ->assertSet('box', 'link')->assertSet('search', 'HUB-2')->assertSet('originalId', (string) $this->other->id);

        expect(IssueChange::query()->count())->toBe($kept);
    })->with([IssueLinkType::Related, IssueLinkType::Blocks, IssueLinkType::BlockedBy, IssueLinkType::DuplicatedBy]);

    test('the original it already has is refused in the box', function () {
        ($this->link)($this->issue, IssueLinkType::DuplicateOf, $this->other);

        fillLinkBox(issuePage(), IssueLinkType::DuplicateOf, $this->other)->call('addLink')
            ->assertSee('HUB-1 already has that link: Duplicate of HUB-2.')->assertDispatched('triage-changed')->assertSet('box', 'link');
    });

    test('a link that would make a loop is refused in the box', function (IssueLinkType $type, string $reason) {
        ($this->link)($this->other, $type, $this->issue);

        fillLinkBox(issuePage(), $type, $this->other)->call('addLink')->assertHasErrors('link')->assertSee($reason)
            ->assertSet('box', 'link')->assertSet('search', 'HUB-2')->assertNotDispatched('modal-close');

        expect($this->issue->outgoingLinks()->count())->toBe(0);
    })->with([
        [IssueLinkType::Blocks, 'HUB-2 already blocks HUB-1'],
        [IssueLinkType::DuplicateOf, 'HUB-2 is already a duplicate of HUB-1'],
    ]);

    test('an out-of-date page does not make this issue a duplicate, whatever status it showed', function (IssueStatus $shown) {
        if ($shown === IssueStatus::Duplicate) {
            ($this->link)($this->issue, IssueLinkType::DuplicateOf, $this->third);
        }
        $page = fillLinkBox(issuePage(), IssueLinkType::DuplicateOf, $this->other);
        app(ChangeIssueStatus::class)->handle($this->person, $this->issue, IssueStatus::Done);

        $page->call('addLink')->assertSet('box', null)->assertDispatched('modal-close');

        expectToast($page, "HUB-1 is already in Done, so it wasn't moved.");
        expect($this->issue->fresh()->status)->toBe(IssueStatus::Done)
            ->and($this->issue->outgoingLinks()->count())->toBe(0);
    })->with([IssueStatus::Triage, IssueStatus::Duplicate]);

    test('a page out of date before the box was opened is refused too, and a second try works', function (IssueStatus $shown) {
        if ($shown === IssueStatus::Duplicate) {
            ($this->link)($this->issue, IssueLinkType::DuplicateOf, $this->third);
        }
        $page = issuePage();
        app(ChangeIssueStatus::class)->handle($this->person, $this->issue, IssueStatus::Done);

        fillLinkBox($page, IssueLinkType::DuplicateOf, $this->other)->call('addLink')->assertSet('box', null)->assertDispatched('modal-close');

        expectToast($page, "HUB-1 is already in Done, so it wasn't moved.");
        expect($this->issue->fresh()->status)->toBe(IssueStatus::Done)
            ->and($this->issue->outgoingLinks()->count())->toBe(0);

        expectToast(fillLinkBox($page, IssueLinkType::DuplicateOf, $this->other)->call('addLink'), 'HUB-1 moved to Duplicate.');
        expect($this->issue->fresh()->status)->toBe(IssueStatus::Duplicate);
    })->with([IssueStatus::Triage, IssueStatus::Duplicate]);

    test('an original given before the box was opened is not replaced from a page that never showed it', function () {
        $page = issuePage();
        ($this->link)($this->issue, IssueLinkType::DuplicateOf, $this->third);

        fillLinkBox($page, IssueLinkType::DuplicateOf, $this->other)->call('addLink')->assertSet('box', null);

        expectToast($page, "HUB-1 is already in Duplicate, so it wasn't moved.");
        expect($this->issue->fresh()->issuesLinkedAs(IssueLinkType::DuplicateOf)->modelKeys())->toBe([$this->third->id]);

        expectToast(fillLinkBox($page, IssueLinkType::DuplicateOf, $this->other)->call('addLink'), 'HUB-1 is now a duplicate of HUB-2, not HUB-3.');
    });

    test('a box cancelled and opened again goes by the status the page then showed', function () {
        $page = issuePage();
        app(ChangeIssueStatus::class)->handle($this->person, $this->issue, IssueStatus::Done);

        // Cancel closes the box in the browser alone, and the page behind it has shown Done since it opened.
        openLinkBox($page)->assertSet('duplicateFrom', 'triage');
        fillLinkBox($page, IssueLinkType::DuplicateOf, $this->other)->assertSet('duplicateFrom', 'done');

        expectToast($page->call('addLink'), 'HUB-1 moved to Duplicate.');
    });

    test('the other kinds are added whatever status the page showed', function (IssueLinkType $type) {
        $page = issuePage();
        app(ChangeIssueStatus::class)->handle($this->person, $this->issue, IssueStatus::Done);

        fillLinkBox($page, $type, $this->other)->call('addLink')->assertHasNoErrors();

        expect($this->issue->fresh()->issuesLinkedAs($type)->modelKeys())->toBe([$this->other->id])
            ->and($this->issue->fresh()->status)->toBe(IssueStatus::Done);
    })->with([IssueLinkType::Related, IssueLinkType::Blocks, IssueLinkType::BlockedBy, IssueLinkType::DuplicatedBy]);

    test("replacing this issue's original does not undo a move made while it was being added", function () {
        ($this->link)($this->issue, IssueLinkType::DuplicateOf, $this->third);
        $page = fillLinkBox(issuePage(), IssueLinkType::DuplicateOf, $this->other);

        // The page reads the original to name it, after it has read the issue and before anything is locked.
        $moved = false;
        DB::listen(function (QueryExecuted $query) use (&$moved): void {
            if (! $moved && str_contains($query->sql, 'from "issue_links"')) {
                $moved = true;
                app(ChangeIssueStatus::class)->handle($this->person, $this->issue->fresh(), IssueStatus::Done);
            }
        });
        $page->call('addLink')->assertSet('box', null)->assertDispatched('triage-changed');

        expectToast($page, "HUB-1 is already in Done, so it wasn't moved.");
        expect($moved)->toBeTrue()
            ->and($this->issue->fresh()->status)->toBe(IssueStatus::Done)
            ->and($this->issue->outgoingLinks()->count())->toBe(0);
    });

    test('the other issue is moved from the status it has now', function () {
        $page = fillLinkBox(issuePage(), IssueLinkType::DuplicatedBy, $this->other);
        app(ChangeIssueStatus::class)->handle($this->person, $this->other, IssueStatus::InReview);

        expectToast($page->call('addLink'), 'HUB-2 moved from In Review to Duplicate.');
    });

    test('each kind can be removed, putting a duplicate back where it was, and the focus goes to the button', function (IssueLinkType $type, string $toast) {
        ($this->link)($this->issue, $type, $this->other);
        $page = issuePage();
        $button = issueDocument($page)->querySelector("[aria-label=\"Remove link to HUB-2 ({$type->label()})\"]");
        expect($button->getAttribute('wire:click'))->toBe("removeLink('{$type->value}', {$this->other->id})");

        $page->call('removeLink', $type->value, $this->other->id)->assertJs("document.getElementById('add-link')?.focus()");

        expectToast($page, $toast);
        in_array($type, [IssueLinkType::DuplicateOf, IssueLinkType::DuplicatedBy], true)
            ? $page->assertDispatched('triage-changed')
            : $page->assertNotDispatched('triage-changed');
        expect($this->issue->fresh()->issuesLinkedAs($type)->all())->toBe([])
            ->and([$this->issue->fresh()->status, $this->other->fresh()->status])->toBe([IssueStatus::Triage, IssueStatus::InProgress])
            ->and(shownTexts($page, 'section li'))->toBe([])
            ->and(issueDocument($page)->querySelector('#add-link'))->not->toBeNull();

        $page->call('toggleChanges');
        expect(implode(' | ', shownTexts($page, 'section li')))
            ->toContain("Ada Member removed the link “{$type->label()} HUB-2”")
            ->toContain("Ada Member added the link “{$type->label()} HUB-2”");
    })->with([
        [IssueLinkType::Related, 'Link to HUB-2 removed.'],
        [IssueLinkType::Blocks, 'Link to HUB-2 removed.'],
        [IssueLinkType::BlockedBy, 'Link to HUB-2 removed.'],
        [IssueLinkType::DuplicateOf, 'Link to HUB-2 removed. HUB-1 moved back to Triage.'],
        [IssueLinkType::DuplicatedBy, 'Link to HUB-2 removed. HUB-2 moved back to In Progress.'],
    ]);

    test('a link that has already gone is not removed again, nor another in its place', function () {
        ($this->link)($this->issue, IssueLinkType::Blocks, $this->other);
        ($this->link)($this->issue, IssueLinkType::Blocks, $this->third);
        $page = issuePage()->call('removeLink', 'blocks', $this->other->id);
        $kept = IssueChange::query()->count();

        $page->call('removeLink', 'blocks', $this->other->id)->assertNotDispatched('toast-show');

        expect(IssueChange::query()->count())->toBe($kept)
            ->and(shownTexts($page, 'section li'))->toBe(['HUB-3 Paint the fence Todo']);
    });

    test('the second click of a double click is stopped on the remove buttons only', function () {
        ($this->link)($this->issue, IssueLinkType::Blocks, $this->other);
        Issue::factory()->inProject($this->hub)->create(['parent_id' => $this->issue->id]);

        [$subIssues, $links] = iterator_to_array(issueDocument(issuePage())->querySelectorAll('section ul'));

        expect($links->getAttribute('x-on:click.capture'))
            ->toBe("if (\$event.detail > 1 && \$event.target.closest('button')) \$event.stopPropagation()")
            ->and($subIssues->hasAttribute('x-on:click.capture'))->toBeFalse();
    });

    test('the number of queries to remove a link does not grow with the links', function (IssueLinkType $type) {
        $this->freezeSecond(); // Touching an issue again in the same second makes no query, so the clock would change the count.
        $add = fn (int $count) => Issue::factory()->count($count)->inProject($this->hub)->create()
            ->each(fn (Issue $other) => ($this->link)($this->issue, $type, $other));
        $queries = function () use ($type): int {
            $page = issuePage();
            $linked = $this->issue->fresh()->issuesLinkedAs($type)->last();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $page->call('removeLink', $type->value, $linked->id);
            DB::disableQueryLog();
            expectToast($page, "Link to {$linked->identifier()} removed.");

            return count(DB::getQueryLog());
        };

        $add(3);
        $withThree = $queries();
        $add(10);

        expect($queries())->toBe($withThree);
    })->with(['stored from this issue' => IssueLinkType::Related, 'stored to this issue' => IssueLinkType::BlockedBy]);

    test('two links to one issue have buttons with different names', function () {
        ($this->link)($this->issue, IssueLinkType::Related, $this->other);
        ($this->link)($this->issue, IssueLinkType::Blocks, $this->other);

        $names = collect(issueDocument(issuePage())->querySelectorAll('section li button'))->map(fn ($button): string => $button->getAttribute('aria-label'));

        expect($names->all())->toBe(['Remove link to HUB-2 (Related)', 'Remove link to HUB-2 (Blocks)']);
    });

    test('a second press adds nothing, and opening a box empties the one before', function () {
        $page = fillLinkBox(issuePage(), IssueLinkType::Blocks, $this->other)->call('openParent')
            ->assertSet('box', 'parent')->assertSet('search', '')->assertSet('originalId', '')->assertSet('linkType', IssueLinkType::Related)
            ->call('addLink')->assertHasNoErrors()->call('markDuplicate')->assertHasNoErrors();
        $page->set('search', 'HUB-2')->call('move', 'triage', 'duplicate')->assertSet('box', 'duplicate')->assertSet('search', '')
            ->call('setParent')->assertHasNoErrors()->call('addLink')->assertHasNoErrors();
        expect(IssueChange::query()->count())->toBe(0);

        fillLinkBox($page, IssueLinkType::Blocks, $this->other)->call('addLink')->call('addLink')->assertHasNoErrors()->assertNotDispatched('toast-show');
        expect(IssueChange::query()->count())->toBe(2);
    });

    test('the open description editor is left as it was by links and the parent', function () {
        $page = issuePage()->call('editDescription');
        $editor = fn (): string => issueDocument($page)->querySelector('[wire\:key="description-editor"], [wire\:name="description-editor"]')->getAttribute('wire:id');
        $before = $editor();

        fillLinkBox($page, IssueLinkType::Blocks, $this->other)->call('addLink')->assertHasNoErrors();
        expect($editor())->toBe($before);
        $page->call('removeLink', 'blocks', $this->other->id);
        expect($editor())->toBe($before);
        $page->call('openParent')->set('search', 'HUB-2')->set('originalId', (string) $this->other->id)->call('setParent')->assertHasNoErrors();
        expect($editor())->toBe($before)
            ->and($this->issue->fresh()->parent_id)->toBe($this->other->id);
    });
});

describe('the parent', function () {
    test('it can be set, in any project, then changed and removed', function () {
        $elsewhere = Issue::factory()->inProject(Project::factory()->create(['key' => 'SHED']))->create(['title' => 'The shed']);
        $other = Issue::factory()->inProject($this->hub)->create(['title' => 'The garden']);
        $page = issuePage();
        expect(shownTexts($page, '#set-parent'))->toBe(['Set parent']);

        $page->call('openParent')->assertDispatched('modal-show');
        expect(issueDocument($page)->querySelector('dialog[data-modal="parent"] input')->hasAttribute('autofocus'))->toBeTrue();
        $page->set('search', 'shed')->set('originalId', (string) $elsewhere->id)->call('setParent')
            ->assertHasNoErrors()->assertDispatched('modal-close')->assertSet('box', null);
        expectToast($page, 'Parent set to SHED-1.');
        expect(shownTexts($page, '#set-parent'))->toBe(['Change parent'])
            ->and(shownTexts($page, 'section li'))->toBe(['SHED-1 The shed Triage']);

        $page->call('setParent')->assertHasNoErrors()->assertNotDispatched('toast-show');
        $page->call('openParent')->set('search', 'HUB-2')->set('originalId', (string) $other->id)->call('setParent');
        expectToast($page, 'Parent set to HUB-2.');

        expect(issueDocument($page)->querySelector('[aria-label="Remove parent"]')->getAttribute('wire:click'))->toBe('removeParent');
        expectToast($page->call('removeParent')->assertJs("document.getElementById('set-parent')?.focus()"), 'HUB-2 is no longer the parent.');
        $page->call('removeParent')->assertNotDispatched('toast-show');
        expect($this->issue->fresh()->parent_id)->toBeNull()
            ->and($page->call('toggleChanges')->html())->toContain('changed the parent from “none” to “SHED-1”')
            ->toContain('changed the parent from “SHED-1” to “HUB-2”')
            ->toContain('changed the parent from “HUB-2” to “none”');
    });

    test('nothing chosen, the parent it has, and an issue under it are refused in the box', function () {
        $parent = Issue::factory()->inProject($this->hub)->create();
        $child = Issue::factory()->inProject($this->hub)->create(['parent_id' => $this->issue->id]);
        $this->issue->forceFill(['parent_id' => $parent->id])->save();
        $page = issuePage()->call('openParent')->call('setParent')->assertHasErrors('originalId')->assertSee('Say which issue is the parent.');

        $page->set('search', 'HUB-2')->set('originalId', (string) $parent->id)->call('setParent')
            ->assertHasErrors('parent')->assertSee('HUB-2 is already the parent.')
            ->set('search', 'HUB-3')->set('originalId', (string) $child->id)->call('setParent')
            ->assertHasErrors('parent')->assertSee("HUB-3 is under HUB-1, so it can't be its parent.")
            ->assertSet('box', 'parent')->assertSet('search', 'HUB-3')->assertSet('originalId', (string) $child->id);

        expect($this->issue->fresh()->parent_id)->toBe($parent->id)
            ->and(IssueChange::query()->count())->toBe(0);
    });

    test('one changed since the page was shown is named when removed, and replaced by the last choice', function () {
        [$shown, $meanwhile, $chosen] = Issue::factory()->count(3)->inProject($this->hub)->create();
        $set = fn (Issue $parent) => app(SetIssueParent::class)->handle($this->person, $this->issue, $parent);
        $latest = fn (): array => IssueChange::query()->orderByDesc('id')->first()->only(['old_value', 'new_value']);
        $set($shown);

        $page = issuePage()->assertSee($shown->title);
        $set($meanwhile);
        expectToast($page->call('removeParent'), 'HUB-3 is no longer the parent.');
        expect($this->issue->fresh()->parent_id)->toBeNull()
            ->and($latest())->toBe(['old_value' => 'HUB-3', 'new_value' => null]);

        $page->call('openParent')->set('search', 'HUB-4')->set('originalId', (string) $chosen->id);
        $set($meanwhile);
        expectToast($page->call('setParent')->assertHasNoErrors(), 'Parent set to HUB-4.');
        expect($this->issue->fresh()->parent_id)->toBe($chosen->id)
            ->and($latest())->toBe(['old_value' => 'HUB-3', 'new_value' => 'HUB-4']);
    });

    test('a sub-issue is started from a link to the form with this issue as the parent', function () {
        $link = issueDocument(issuePage())->querySelector('#add-sub-issue');

        expect(trim($link->textContent))->toBe('Add a sub-issue')
            ->and($link->getAttribute('href'))->toBe(route('issues.create', ['parent' => 'HUB-1']))
            ->and($link->hasAttribute('wire:navigate'))->toBeTrue();
    });

    test('sub-issues have no remove button', function () {
        Issue::factory()->inProject($this->hub)->create(['parent_id' => $this->issue->id]);

        expect(issueDocument(issuePage())->querySelectorAll('section li button'))->toHaveCount(0);
    });
});

describe('forged requests', function () {
    test("a link the issue doesn't have is not removed", function () {
        [$other, $third] = Issue::factory()->count(2)->inProject($this->hub)->create();
        app(LinkIssues::class)->handle($this->person, $this->issue, IssueLinkType::Blocks, $other);
        app(LinkIssues::class)->handle($this->person, $other, IssueLinkType::Blocks, $third);

        issuePage()->call('removeLink', 'blocks', $third->id)
            ->call('removeLink', 'related', $other->id)
            ->call('removeLink', 'blocks', (string) $other->id)
            ->assertNotDispatched('toast-show');

        expect(IssueChange::query()->count())->toBe(4);
    });

    test('a link and a parent are added once when asked for twice in one request', function () {
        $other = Issue::factory()->inProject($this->hub)->create();
        $call = fn (string $method): array => ['method' => $method, 'params' => [], 'path' => ''];

        openLinkBox(issuePage())
            ->update(calls: [$call('addLink'), $call('addLink')], updates: ['search' => 'HUB-2', 'originalId' => (string) $other->id])->assertOk()
            ->call('openParent')
            ->update(calls: [$call('setParent'), $call('setParent')], updates: ['search' => 'HUB-2', 'originalId' => (string) $other->id])->assertOk();

        expect(IssueChange::query()->count())->toBe(3)
            ->and($this->issue->fresh()->parent_id)->toBe($other->id);
    });

    test('arguments that are not one of the choices change nothing', function (mixed $value) {
        $page = issuePage();

        foreach (['setPriority', 'setReporter', 'setInitiative', 'addLabel', 'removeLabel', 'removeLink'] as $method) {
            $page->call($method, $value)->assertOk();
        }

        $page->call('removeLink', 'blocks', $value)->assertOk()->call('removeLink', $value, $this->issue->id)->assertOk()
            ->call('openLink', $value)->assertOk()->assertSet('box', null)->assertNotDispatched('modal-show')
            ->call('openLink', 'triage')->call('chooseLinkType', $value)->assertOk()->assertSet('linkType', IssueLinkType::Related);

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

        $methods = [
            'move', 'markDuplicate', 'setPriority', 'setReporter', 'setInitiative', 'addLabel', 'removeLabel',
            'openLink', 'chooseLinkType', 'addLink', 'removeLink', 'setParent', 'removeParent',
        ];

        foreach ($methods as $method) {
            $page->call($method)->assertOk()->assertSet('box', null);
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

test('comments that mention issues are looked up together, however many there are', function () {
    $shed = Project::factory()->create(['key' => 'SHED']);
    $add = function (int $count) use ($shed): void {
        foreach (range(1, $count) as $number) {
            $mentioned = Issue::factory()->inProject($number % 2 === 0 ? $shed : $this->hub)->create();
            Comment::factory()->for($this->issue)->by($this->person)->create(['body' => "See {$mentioned->identifier()}."]);
        }
    };
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page = Livewire::test('issue-comments', ['issue' => $this->issue->fresh()]);
        DB::disableQueryLog();

        expect(issueDocument($page)->querySelectorAll('li .markdown a[title]'))->toHaveCount($this->issue->comments()->count());

        return count(DB::getQueryLog());
    };

    $add(2);
    $two = $queries();
    $add(18);

    expect($queries())->toBe($two);
});

test('a page of comments links 5,000 ids at most, in page order, on every render and in its comments alone', function () {
    $identifier = $this->issue->identifier();
    // Nine comments use 4,500, at 500 each, and the tenth 300 more, which leaves the eleventh 200.
    foreach ([...array_fill(0, 9, 600), 300, 600] as $ids) {
        Comment::factory()->for($this->issue)->by($this->person)->create(['body' => str_repeat("{$identifier} ", $ids)]);
    }
    $linksInEach = fn (Testable $page): array => array_map(
        fn (Element $comment): int => $comment->querySelectorAll('.markdown a[title]')->length,
        iterator_to_array(issueDocument($page)->querySelectorAll('section li'), false),
    );
    $expected = [...array_fill(0, 9, 500), 300, 200];

    $page = Livewire::test('issue-comments', ['issue' => $this->issue]);
    expect($linksInEach($page))->toBe($expected);

    expect($linksInEach($page->call('$refresh')))->toBe($expected);

    $page->set('body', "And {$identifier}.")->call('add')->assertHasNoErrors();
    expect($linksInEach($page))->toBe([...$expected, 0]);

    expect(app(RenderMarkdown::class)->handle($identifier)->toHtml())->toContain('<a ');
});

test('the number of queries does not grow with the comments, links, sub-issues, labels or changes', function () {
    $add = function (int $count): void {
        foreach (range(1, $count) as $number) {
            Comment::factory()->for($this->issue)->by(User::factory()->create())->create();
            Comment::factory()->for($this->issue)->by(Program::factory()->create())->create();
            Issue::factory()->create(['parent_id' => $this->issue->id]);
            $this->issue->pullRequests()->attach(PullRequest::factory()->create());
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
        ->and([IssueChange::query()->count(), IssueStatusChange::query()->count()])->toBe([80, 40]); // Each link is kept twice.
});

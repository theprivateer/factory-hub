<?php

use App\Actions\Issues\CreateIssue;
use App\Actions\Markdown\RenderMarkdown;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\IssueChange;
use App\Models\Label;
use App\Models\LabelGroup;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->hub = Project::factory()->create(['name' => 'Hub', 'key' => 'HUB']);
    $this->shed = Project::factory()->create(['name' => 'Shed', 'key' => 'SHED']);
    $this->person = User::factory()->create(['name' => 'Ada Member']);
    $this->actingAs($this->person);
});

/**
 * The form, opened at an address with this query.
 *
 * @param  array<string, mixed>  $query
 */
function newIssuePage(array $query = ['project' => 'HUB']): Testable
{
    return Livewire::withQueryParams($query)->test('pages::new-issue');
}

/**
 * The value each menu's button shows, by the button's id.
 *
 * @return array<string, string>
 */
function chosenValues(Testable $page): array
{
    $values = [];

    foreach (['project', 'status', 'priority', 'reporter', 'initiative', 'labels'] as $field) {
        $values[$field] = shownTexts($page, "#issue-{$field}")[0];
    }

    return $values;
}

function numbersGiven(): int
{
    return (int) Project::query()->sum('last_issue_number');
}

const GO_TO_ISSUE = "(url) => { \$el.setAttribute('wire:effects', '{}'); Livewire.navigate(url) }";

describe('creating', function () {
    test('a title alone makes the next issue in Triage, from the person signed in', function () {
        Issue::factory()->inProject($this->hub)->create();

        $page = newIssuePage()->set('title', '  Mend the gate ')->call('create')->assertHasNoErrors();

        $issue = Issue::findByIdentifier('HUB-2');
        expect($issue)
            ->title->toBe('Mend the gate')
            ->description->toBeNull()
            ->status->toBe(IssueStatus::Triage)
            ->priority->toBe(IssuePriority::None)
            ->reporter_id->toBe($this->person->id)
            ->initiative_id->toBeNull()
            ->parent_id->toBeNull()
            ->and($issue->actor->is($this->person))->toBeTrue()
            ->and($issue->labels()->count())->toBe(0);
        expectToast($page, 'HUB-2 created.');
    });

    test('every field is kept', function () {
        $rae = User::factory()->create(['name' => 'Rae Reporter']);
        $garden = Initiative::factory()->inProject($this->hub)->create(['name' => 'Garden']);
        [$bug, $web] = [Label::factory()->create(['name' => 'Bug']), Label::factory()->create(['name' => 'Web'])];
        $parent = Issue::factory()->inProject($this->shed)->create(['title' => 'The shed']);

        $page = newIssuePage([])->call('setProject', $this->hub->id)->set('title', 'Mend the gate')->set('text', "It **sticks**.\r\n")
            ->call('setStatus', 'todo')->call('setPriority', 2)->call('setReporter', $rae->id)->call('setInitiative', $garden->id)
            ->call('addLabel', $bug->id)->call('addLabel', $web->id)
            ->call('openParent')->assertDispatched('modal-show')->set('search', 'shed')->set('originalId', (string) $parent->id)
            ->call('setParent')->assertDispatched('modal-close');
        expect(chosenValues($page))->toBe([
            'project' => 'Hub', 'status' => 'Todo', 'priority' => 'High', 'reporter' => 'Rae Reporter', 'initiative' => 'Garden', 'labels' => '2 labels',
        ])
            ->and(shownTexts($page, '#issue-parent'))->toBe(['SHED-1 The shed'])
            ->and(shownTexts($page, '#set-parent'))->toBe(['Change parent']);

        $page->call('create')->assertHasNoErrors();

        $issue = Issue::findByIdentifier('HUB-1');
        expect($issue->only(['title', 'description', 'status', 'priority', 'reporter_id', 'initiative_id', 'parent_id']))->toBe([
            'title' => 'Mend the gate',
            'description' => 'It **sticks**.',
            'status' => IssueStatus::Todo,
            'priority' => IssuePriority::High,
            'reporter_id' => $rae->id,
            'initiative_id' => $garden->id,
            'parent_id' => $parent->id,
        ])
            ->and($issue->labels()->pluck('name')->all())->toEqualCanonicalizing(['Bug', 'Web'])
            ->and($issue->actor->is($this->person))->toBeTrue();
    });

    test('creating it is the only thing in its changes, with version 1 of its description', function () {
        newIssuePage()->set('title', 'Mend the gate')->set('text', 'It sticks.')->call('setPriority', 1)->call('create');

        $issue = Issue::query()->sole();
        expect(shownTexts(Livewire::test('pages::issue', ['identifier' => 'HUB-1'])->call('toggleChanges'), 'section li')[0])
            ->toStartWith('Ada Member created it in Triage')
            ->and(IssueChange::query()->count())->toBe(0)
            ->and($issue->statusChanges()->count())->toBe(1)
            ->and($issue->descriptionVersions()->pluck('body', 'version')->all())->toBe([1 => 'It sticks.']);
    });

    test('the form gives way to a message and the page goes to the issue, once however often it is pressed', function () {
        $page = newIssuePage()->set('title', 'Mend the gate')->call('create')
            ->assertSet('closed', true)->assertJs(GO_TO_ISSUE, route('issues.show', 'HUB-1'));

        $form = issueDocument($page);
        expect(shownTexts($page, 'h1'))->toBe(['HUB-1 was created.'])
            ->and($form->querySelector('input, textarea, #create-issue, [x-data^="markdownEditor"]'))->toBeNull()
            ->and(array_map(fn ($link) => $link->getAttribute('href'), iterator_to_array($form->querySelectorAll('a'), false)))
            ->toBe([route('issues.show', 'HUB-1'), route('issues.create')]);

        $page->call('create')->assertNotDispatched('toast-show');
        expect(Issue::query()->count())->toBe(1)->and(numbersGiven())->toBe(1);
    });
});

describe('the address', function () {
    test('it chooses the project and the parent, and where Cancel goes', function (array $query, string $project, array $parent, string $cancel) {
        Issue::factory()->inProject($this->shed)->create(['title' => 'The shed']);

        $page = newIssuePage($query)->assertOk();

        expect(chosenValues($page)['project'])->toBe($project)
            ->and(shownTexts($page, '#issue-parent'))->toBe($parent)
            ->and(parse_url(issueDocument($page)->querySelector('#cancel-issue')->getAttribute('href'), PHP_URL_PATH))->toBe($cancel);
    })->with([
        'nothing' => [[], 'Choose a project', [], '/triage'],
        'a project' => [['project' => 'hub'], 'Hub', [], '/projects/HUB'],
        'a parent' => [['parent' => 'shed-1'], 'Shed', ['SHED-1 The shed'], '/issues/SHED-1'],
        'both' => [['project' => 'HUB', 'parent' => 'SHED-1'], 'Hub', ['SHED-1 The shed'], '/issues/SHED-1'],
        'unknown ones' => [['project' => 'NOPE', 'parent' => 'HUB-99'], 'Choose a project', [], '/triage'],
        'arrays' => [['project' => ['HUB'], 'parent' => ['a' => ['SHED-1']]], 'Choose a project', [], '/triage'],
        'null bytes' => [['project' => "HU\0B", 'parent' => "SHED-1\0"], 'Choose a project', [], '/triage'],
        'not UTF-8' => [['project' => "\xFF\xFE", 'parent' => "\xFF-1"], 'Choose a project', [], '/triage'],
    ]);

    test('it fills in nothing else, and opening it makes nothing', function () {
        newIssuePage([
            'project' => 'HUB', 'title' => 'Forged', 'text' => 'Forged', 'status' => 'done', 'priority' => '1', 'reporterId' => '99',
            'labelIds' => ['1'], 'search' => 'x',
        ])->assertSet('title', '')->assertSet('text', '')->assertSet('status', IssueStatus::Triage)->assertSet('priority', IssuePriority::None)
            ->assertSet('reporterId', $this->person->id)->assertSet('labelIds', [])->assertSet('search', '');

        $this->get('/issues/new?project=HUB&title=Forged')->assertOk()->assertDontSee('Forged</');
        expect(Issue::query()->count())->toBe(0);
    });

    test('the only project there is needs no choosing', function () {
        $this->shed->delete();

        expect(chosenValues(newIssuePage([]))['project'])->toBe('Hub');
    });

    test('the focus starts on the project until there is one, then on the title', function (array $query, string $id) {
        $focused = issueDocument(newIssuePage($query))->querySelectorAll('[autofocus]');

        expect($focused)->toHaveCount(1)->and($focused[0]->id)->toBe($id);
    })->with([[[], 'issue-project'], [['project' => 'HUB'], 'issue-title']]);

    test('each page has a creation key of its own', function () {
        $key = newIssuePage()->get('creationKey');

        expect($key)->toBeUuid()->not->toBe(newIssuePage()->get('creationKey'));
    });
});

describe('choosing', function () {
    test('another project keeps everything but an initiative in the old one, and says so', function () {
        $garden = Initiative::factory()->inProject($this->hub)->create(['name' => 'Garden']);
        Initiative::factory()->inProject($this->shed)->create(['name' => 'Roof']);
        $label = Label::factory()->create(['name' => 'Bug']);
        $parent = Issue::factory()->inProject($this->hub)->create();
        $page = newIssuePage(['parent' => 'HUB-1'])->set('title', 'Mend the gate')->set('text', 'It sticks.')
            ->call('setStatus', 'todo')->call('setPriority', 1)->call('setInitiative', $garden->id)->call('addLabel', $label->id);

        $page->call('setProject', $this->shed->id);

        expect(chosenValues($page))->toBe([
            'project' => 'Shed', 'status' => 'Todo', 'priority' => 'Urgent', 'reporter' => 'Ada Member', 'initiative' => 'No initiative', 'labels' => '1 label',
        ])->and(shownTexts($page, '#initiative-note'))->toBe(['Garden is in Hub, so it was taken off.']);
        $page->assertSet('title', 'Mend the gate')->assertSet('text', 'It sticks.')->assertSet('parentId', $parent->id)
            ->assertSee('Roof')->call('create')->assertHasNoErrors();
        expect(Issue::findByIdentifier('SHED-1')->initiative_id)->toBeNull();
    });

    test('with no project it says why there are no initiatives', function () {
        Initiative::factory()->inProject($this->hub)->create(['name' => 'Garden']);

        $page = newIssuePage([])->assertDontSee('Garden');
        expect(shownTexts($page, '#initiative-note'))->toBe(['Choose a project to see its initiatives.'])
            ->and(shownTexts($page->call('setProject', $this->hub->id)->assertSee('Garden'), '#initiative-note'))->toBe(['']);
    });

    test('a label takes off another from its pick-one group, and only that', function () {
        $type = LabelGroup::factory()->pickOne()->create(['name' => 'Type']);
        $platform = LabelGroup::factory()->pickAny()->create(['name' => 'Platform']);
        [$bug, $feature] = [Label::factory()->inGroup($type)->create(['name' => 'Bug']), Label::factory()->inGroup($type)->create(['name' => 'Feature'])];
        [$web, $ios] = [Label::factory()->inGroup($platform)->create(['name' => 'Web']), Label::factory()->inGroup($platform)->create(['name' => 'iOS'])];
        [$loose, $other] = [Label::factory()->create(['name' => 'Loose']), Label::factory()->create(['name' => 'Other one'])];
        $page = newIssuePage()->set('title', 'Mend the gate');

        foreach ([$bug, $web, $ios, $loose, $other, $feature, $feature] as $label) {
            $page->call('addLabel', $label->id);
        }
        $page->call('removeLabel', $web->id)->call('create')->assertHasNoErrors();

        expect(Issue::query()->sole()->labels()->pluck('name')->all())->toEqualCanonicalizing(['Feature', 'iOS', 'Loose', 'Other one']);
    });

    test('Duplicate and retired labels are not offered', function () {
        Label::factory()->retired()->create(['name' => 'Old']);

        newIssuePage()->assertDontSee('Duplicate')->assertDontSee('Old')->assertSee('Canceled');
    });

    test('the parent is one of the results, and can be taken off again', function () {
        [$parent, $other] = [Issue::factory()->inProject($this->hub)->create(['title' => 'The gate']), Issue::factory()->inProject($this->hub)->create(['title' => 'Paint'])];

        $page = newIssuePage()->call('openParent')->call('setParent')->assertHasErrors('originalId')->assertSee('Say which issue is the parent.')
            ->set('search', 'gate')->set('originalId', (string) $other->id)->call('setParent')->assertHasErrors('originalId')
            ->assertSet('parentId', null)->assertNotDispatched('modal-close');
        expect(issueDocument($page)->querySelector('dialog[data-modal="parent"] input')->hasAttribute('autofocus'))->toBeTrue();

        $page->set('originalId', (string) $parent->id)->call('setParent')->assertHasNoErrors()->assertSet('parentId', $parent->id)
            ->assertSet('search', '')->assertSet('choosingParent', false)
            ->call('removeParent')->assertSet('parentId', null)->assertJs("document.getElementById('set-parent')?.focus()");
    });
});

describe('refusals', function () {
    test('each is shown by its field, with the focus on the first, and everything stays', function (Closure $prepare, array $fields, string $message, string $focus) {
        $page = newIssuePage()->set('title', 'Mend the gate')->set('text', 'It sticks.')->call('setPriority', 1);
        $prepare($page, $this);
        $given = numbersGiven();
        $before = $page->instance()->all();

        $page->call('create')->assertHasErrors($fields)->assertSee($message)->assertJs("document.getElementById('{$focus}')?.focus()")
            ->assertSet('closed', false);

        expect($page->instance()->all())->toEqual($before)
            ->and(Issue::query()->where('priority', 1)->count())->toBe(0)
            ->and(numbersGiven())->toBe($given)
            ->and(issueDocument($page)->getElementById($focus))->not->toBeNull();
    })->with([
        'no title' => [fn (Testable $page) => $page->set('title', " \0"), ['title'], 'The title field is required.', 'issue-title'],
        'a title too long' => [fn (Testable $page) => $page->set('title', str_repeat('a', 256)), ['title'], 'must not be greater than 255 characters', 'issue-title'],
        'a label retired meanwhile' => [function (Testable $page) {
            $label = Label::factory()->create(['name' => 'Old']);
            $page->call('addLabel', $label->id);
            $label->forceFill(['retired_at' => now()])->save();
        }, ['labels'], "Old is retired and can't be added.", 'issue-labels'],
        'a parent deleted meanwhile' => [function (Testable $page, $test) {
            $parent = Issue::factory()->inProject($test->hub)->create(['title' => 'The gate']);
            $page->call('openParent')->set('search', 'gate')->set('originalId', (string) $parent->id)->call('setParent');
            $parent->delete();
        }, ['parent'], "The parent issue doesn't exist.", 'set-parent'],
        'an initiative moved meanwhile' => [function (Testable $page, $test) {
            $garden = Initiative::factory()->inProject($test->hub)->create(['name' => 'Garden']);
            $page->call('setInitiative', $garden->id);
            $garden->forceFill(['project_id' => $test->shed->id])->save();
        }, ['initiative'], 'Garden is in another project.', 'issue-initiative'],
        'a reporter removed meanwhile' => [function (Testable $page) {
            $rae = User::factory()->create(['name' => 'Rae Reporter']);
            $page->call('setReporter', $rae->id);
            $rae->delete();
        }, ['reporter'], 'Choose a reporter.', 'issue-reporter'],
        'a reporter removed as it is saved' => [function (Testable $page) {
            $rae = User::factory()->create(['name' => 'Rae Reporter']);
            $page->call('setReporter', $rae->id);
            $removed = false;
            DB::listen(function (QueryExecuted $query) use ($rae, &$removed): void {
                if (! $removed && str_contains($query->sql, 'from "users" order by "name"')) {
                    $removed = true;
                    $rae->delete();
                }
            });
        }, ['reporter'], "Rae Reporter isn't in Hub any more. Choose another reporter.", 'issue-reporter'],
        'two at once' => [function (Testable $page) {
            $label = Label::factory()->create(['name' => 'Old']);
            $page->call('addLabel', $label->id)->set('title', '');
            $label->forceFill(['retired_at' => now()])->save();
        }, ['title'], 'The title field is required.', 'issue-title'],
    ]);

    test('no project is refused, and the reason goes once one is chosen', function () {
        $page = newIssuePage([])->set('title', 'Mend the gate')->call('create')
            ->assertHasErrors('project')->assertSee('Choose a project.')->assertJs("document.getElementById('issue-project')?.focus()");
        expect(Issue::query()->count())->toBe(0);

        $page->call('setProject', $this->hub->id)->assertHasNoErrors()->call('create')->assertHasNoErrors();
        expect(Issue::query()->sole()->identifier())->toBe('HUB-1');
    });

    test('a label retired meanwhile stays in the menu to take off', function () {
        $label = Label::factory()->create(['name' => 'Old']);
        $page = newIssuePage()->set('title', 'Mend the gate')->call('addLabel', $label->id);
        $label->forceFill(['retired_at' => now()])->save();

        $page->call('create')->assertSee('Old (retired)')->call('removeLabel', $label->id)->assertHasNoErrors()->assertDontSee('Old (retired)')
            ->call('addLabel', $label->id)->assertSet('labelIds', [])->call('create')->assertHasNoErrors();
        expect(Issue::query()->sole()->labels()->count())->toBe(0);
    });
});

describe('pressing again after a lost answer', function () {
    beforeEach(function () {
        $this->garden = Initiative::factory()->inProject($this->hub)->create();
        $this->labels = Label::factory()->count(2)->create();
        $this->parent = Issue::factory()->inProject($this->shed)->create(['title' => 'The shed']);
        $this->rae = User::factory()->create();
        $this->page = newIssuePage()->set('title', 'Mend the gate')->set('text', 'It sticks.')->call('setInitiative', $this->garden->id)
            ->call('addLabel', $this->labels[1]->id)->call('addLabel', $this->labels[0]->id);

        // What the lost press made.
        app(CreateIssue::class)->handle(
            $this->person, $this->hub, $this->person, 'Mend the gate', 'It sticks.',
            initiative: $this->garden, labels: $this->labels, creationKey: $this->page->get('creationKey'),
        );
    });

    test('with nothing changed it goes to the issue already made', function () {
        $this->page->set('title', ' Mend the gate ')->set('text', "It sticks.\r\n")->call('create')->assertSet('created', 'HUB-1')
            ->assertJs(GO_TO_ISSUE, route('issues.show', 'HUB-1'));

        expect(Issue::query()->count())->toBe(2)->and(numbersGiven())->toBe(2);
    });

    test('with anything changed it stays, says so, and makes nothing', function (Closure $change) {
        $change($this->page, $this);
        $before = $this->page->instance()->all();

        $this->page->call('create')->assertSet('closed', false)->assertSet('created', null)->assertHasNoErrors()
            ->assertSee("HUB-1 was already created from this page. Your latest changes aren't in it.")
            ->assertJs("document.getElementById('already-made')?.focus()")->assertNotDispatched('toast-show');

        $link = issueDocument($this->page)->querySelector('#already-made a');
        expect([$link->getAttribute('href'), $link->getAttribute('target')])->toBe([route('issues.show', 'HUB-1'), '_blank'])
            ->and($this->page->instance()->all())->toEqual([...$before, 'alreadyMade' => 'HUB-1'])
            ->and(Issue::query()->count())->toBe(2)->and(numbersGiven())->toBe(2);
    })->with([
        'the title' => [fn (Testable $page) => $page->set('title', 'Mend the fence')],
        'the title emptied' => [fn (Testable $page) => $page->set('title', '')],
        'the description' => [fn (Testable $page) => $page->set('text', 'It squeaks.')],
        'the status' => [fn (Testable $page) => $page->call('setStatus', 'todo')],
        'the priority' => [fn (Testable $page) => $page->call('setPriority', 4)],
        'the reporter' => [fn (Testable $page, $test) => $page->call('setReporter', $test->rae->id)],
        'the initiative' => [fn (Testable $page) => $page->call('clearInitiative')],
        'the project' => [fn (Testable $page, $test) => $page->call('setProject', $test->shed->id)],
        'a label' => [fn (Testable $page, $test) => $page->call('removeLabel', $test->labels[0]->id)],
        'the parent' => [fn (Testable $page, $test) => $page->call('openParent')->set('search', 'shed')->set('originalId', (string) $test->parent->id)->call('setParent')],
    ]);
});

describe('the text', function () {
    test('the preview is what the issue then shows', function (string $text) {
        $page = newIssuePage()->set('title', 'Mend the gate')->set('text', $text)->call('preview');
        $preview = issueDocument($page)->querySelector('.markdown')->innerHTML;
        expect(shownTexts($page, '[aria-pressed="true"]'))->toBe(['Preview']);

        $page->call('create')->assertHasNoErrors();

        expect(issueDocument(Livewire::test('pages::issue', ['identifier' => 'HUB-1']))->querySelector('.markdown')->innerHTML)->toBe($preview)
            ->and($preview)->not->toBe('');
    })->with([
        'formatted' => ["\r\n# Gate\r\n\r\n+++ Notes\r\n\r\nA **note**.\r\n\r\n+++\r\n\r\n| a | b |\r\n|---|---|\r\n| 1 | <i>2</i> |\r\n"],
        'too long to format' => [fn (): string => '**Bold**'.str_repeat('[', RenderMarkdown::MAX_BYTES)],
    ]);

    test('the form says whether anything is typed, for when Back brings it again', function () {
        $changed = fn (Testable $page): string => issueDocument($page)->querySelector('[x-data^="markdownEditor"]')->getAttribute('data-changed');
        $page = newIssuePage();

        expect($changed($page))->toBe('false')
            ->and($changed($page->call('setPriority', 1)))->toBe('false')
            ->and($changed($page->set('title', 'Mend')))->toBe('true')
            ->and($changed($page->set('title', ' ')->set('text', " \n")))->toBe('false')
            ->and($changed($page->set('text', 'It sticks.')))->toBe('true');
    });

    test('the editor guards the title too, and only creating stops the typing', function () {
        $page = issueDocument(newIssuePage());
        $editor = $page->querySelector('[x-data^="markdownEditor"]');

        preg_match("/JSON\.parse\('(.*)'\)/s", $editor->getAttribute('x-data'), $json);
        $options = json_decode(json_decode('"'.$json[1].'"'), true);
        $actions = array_map(
            fn ($element): string => str($element->getAttribute('wire:click'))->before('(')->toString(),
            iterator_to_array($page->querySelectorAll('[wire\:click]'), false),
        );

        expect($options)->toMatchArray(['model' => 'text', 'also' => ['title'], 'closable' => false])
            ->and(array_values(array_unique(array_diff($actions, $options['free']))))->toBe(['create'])
            ->and($options['free'])->not->toContain('create')
            ->and($editor->querySelector('#issue-title')->getAttribute('x-bind:readonly'))->toBe('readOnly()')
            ->and($editor->hasAttribute('x-on:keydown.escape'))->toBeFalse()
            ->and($editor->textContent)->not->toContain('Discard your changes?');
    });

    // x-show would show it only after the page has scrolled to it, which leaves it off the screen.
    test('the message for a failure is shown by having text', function () {
        $message = issueDocument(newIssuePage())->querySelector('[x-ref="failure"][role="alert"] > p[x-text="failure"]');

        expect($message->hasAttribute('x-show'))->toBeFalse()
            ->and($message->classList->contains('empty:hidden'))->toBeTrue()
            ->and($message->childNodes->length)->toBe(0);
    });
});

describe('forged requests', function () {
    test('wrong types and keys for what is typed are cleaned away', function (array $updates) {
        $page = newIssuePage()->set('title', 'Mend the gate')->call('openParent');

        $page->update(updates: $updates)->assertOk();
        $page->call('preview')->assertOk()->call('setParent')->assertOk()->call('create')->assertOk();

        expect(Issue::query()->count())->toBe(0);
    })->with([
        'arrays' => [['title' => ['a'], 'text' => ['b'], 'search' => [['c']], 'originalId' => ['d' => 1]]],
        'null' => [['title' => null, 'text' => null, 'search' => null, 'originalId' => null]],
        'numbers' => [['title' => 5, 'text' => 6, 'search' => 1.5, 'originalId' => true]],
        'a key below each' => [['title.0' => 'a', 'text.x' => 'b', 'search.x.y' => 'c', 'originalId.0' => 1]],
        'a value and a key below it' => [['title' => 'a', 'title.0' => 'b', 'text' => 'c', 'text.0.d' => 'e']],
        'null and a key below it' => [['title' => null, 'title.0' => 'b', 'text' => null, 'text.0' => 'e']],
        'a key below it and a value' => [['title.0' => 'c', 'title' => ['a' => null], 'originalId.0' => 'y', 'originalId' => []]],
        'only the text' => [['text' => ['a']]],
    ]);

    test('arguments that are not one of the choices change nothing', function (mixed $value) {
        $page = newIssuePage();
        $before = $page->instance()->all();

        foreach (['setProject', 'setStatus', 'setPriority', 'setReporter', 'setInitiative', 'addLabel', 'removeLabel'] as $method) {
            $page->call($method, $value)->assertOk()->call($method)->assertOk();
        }
        $page->call('setParent')->assertOk()->call('removeParent')->assertOk()->call('clearInitiative')->assertOk();

        expect($page->instance()->all())->toEqual($before);
    })->with([
        'nothing' => [null], 'an array' => [['id' => 1]], 'nested arrays' => [[[['todo']]]], 'text' => ["todo\0"], 'a number as text' => ['1'],
        'a fraction' => [1.5], 'true' => [true], 'a number of nothing' => [999_999], 'a negative number' => [-1],
        'more than the database holds' => ['99999999999999999999'], 'Duplicate' => ['duplicate'],
    ]);

    test("another project's initiative and a retired label are not taken", function () {
        newIssuePage()->call('setInitiative', Initiative::factory()->inProject($this->shed)->create()->id)->assertSet('initiativeId', null)
            ->call('addLabel', Label::factory()->retired()->create()->id)->assertSet('labelIds', []);
    });

    test('the browser cannot set what the page keeps', function (string $property, mixed $value) {
        expect(fn () => newIssuePage()->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
    })->with([
        ['creationKey', 'x'], ['projectId', 1], ['status', 'duplicate'], ['priority', 1], ['reporterId', 1], ['initiativeId', 1],
        ['initiativeNote', 'x'], ['labelIds', [1]], ['labelIds.0', 1], ['parentId', 1], ['choosingParent', true], ['previewing', true],
        ['closed', true], ['created', 'x'], ['alreadyMade', 'x'], ['cancelUrl', 'https://example.com'],
    ]);

    test('two presses in one request make one issue', function () {
        $call = ['method' => 'create', 'params' => [], 'path' => ''];

        newIssuePage()->update(calls: [$call, $call], updates: ['title' => 'Mend the gate'])->assertOk();

        expect(Issue::query()->count())->toBe(1);
    });

    test('names and titles are shown as text', function () {
        $this->hub->update(['name' => '<i>Hub</i>']);
        Issue::factory()->inProject($this->hub)->create(['title' => '<i>Gate</i>']);

        $page = newIssuePage(['parent' => 'HUB-1'])->assertSee('<i>Hub</i>')->assertSee('<i>Gate</i>');

        expect(issueDocument($page)->querySelectorAll('i'))->toHaveCount(0);
    });
});

test('the number of queries does not grow with the labels chosen', function () {
    $queries = function (int $count): int {
        $labels = Label::factory()->count($count)->sequence(fn ($sequence) => ['name' => "Label {$count} {$sequence->index}"])
            ->for(LabelGroup::factory()->pickAny()->create(), 'group')->create();
        $page = newIssuePage();
        $labels->each(fn (Label $label) => $page->call('addLabel', $label->id));
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page->call('setPriority', 1);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $withTwo = $queries(2);

    expect($withTwo)->toBeGreaterThan(0)->and($queries(12))->toBe($withTwo);
});

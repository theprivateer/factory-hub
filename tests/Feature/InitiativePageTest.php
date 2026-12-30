<?php

use App\Actions\Initiatives\ChangeInitiativeStatus;
use App\Actions\Initiatives\CreateInitiative;
use App\Actions\Initiatives\UpdateInitiative;
use App\Contracts\Actor;
use App\Enums\InitiativeStatus;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Initiative;
use App\Models\InitiativeChange;
use App\Models\Issue;
use App\Models\Program;
use App\Models\Project;
use App\Models\User;
use Database\Factories\InitiativeFactory;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->hub = Project::factory()->create(['name' => 'Hub', 'key' => 'HUB']);
    $this->initiative = Initiative::factory()->inProject($this->hub)->create([
        'name' => 'The <i>garden</i>',
        'summary' => 'Tidy <i>it</i>.',
        'description' => "Dig **here**.\n\nPlant it.",
    ]);
    $this->person = User::factory()->create(['name' => 'Ada Member']);
    $this->actingAs($this->person);

    $this->editElsewhere = fn (array $texts) => app(UpdateInitiative::class)->handle(
        $this->person,
        $this->initiative->refresh(),
        $this->initiative->textFingerprint(),
        ...[...$this->initiative->only(['name', 'summary', 'description']), ...$texts],
    );
    $this->savedTexts = fn (): array => array_values($this->initiative->fresh()->only(['name', 'summary', 'description']));
});

function initiativePage(Initiative $initiative): Testable
{
    return Livewire::test('pages::initiative', ['initiative' => $initiative]);
}

function initiativeEditor(Initiative $initiative): Testable
{
    return Livewire::test('initiative-editor', ['initiative' => $initiative]);
}

describe('the page', function () {
    test('it shows the project, name, summary, status, progress, description and then the issues', function () {
        foreach ([IssueStatus::Done, IssueStatus::Todo] as $status) {
            Issue::factory()->inProject($this->hub)->withStatus($status)->create(['title' => "<i>{$status->value}</i>", 'initiative_id' => $this->initiative->id]);
        }
        Issue::factory()->inProject($this->hub)->create(['title' => 'In none']);
        Issue::factory()->inProject($this->hub)->create(['title' => 'In another', 'initiative_id' => Initiative::factory()->inProject($this->hub)->create()->id]);

        $html = $this->get("/initiatives/{$this->initiative->id}")->assertOk()->assertDontSee('In none')->assertDontSee('In another')
            ->assertSeeInOrder(['Hub', 'The <i>garden</i>', 'Tidy <i>it</i>.', 'Backlog', '50%', '1 of 2', 'Edit'])
            ->assertSeeInOrder(['Dig <strong>here</strong>.', 'Issues'], escape: false)
            ->getContent();
        $page = issueDocument($html);

        expect($page->title)->toBe('The <i>garden</i> - '.config('app.name'))
            ->and(shownTexts($html, '#initiative-issues li'))->toBe(['HUB-2 <i>todo</i> Todo', 'HUB-1 <i>done</i> Done'])
            ->and($page->querySelector('#initiative-progress')->getAttribute('href'))->toBe('#initiative-issues')
            ->and($page->querySelector('a[href="'.route('initiatives', ['project' => 'HUB']).'"]')->textContent)->toContain('Hub')
            ->and($page->querySelectorAll('[data-flux-main] i'))->toHaveCount(0);
    });

    test('with no summary, description or issues it says so', function () {
        $bare = Initiative::factory()->inProject($this->hub)->create(['summary' => null, 'description' => null]);

        $this->get("/initiatives/{$bare->id}")->assertOk()->assertSee('No description.')->assertSee('No issues.')->assertSee('No issues to count');
    });

    test('an address that is no initiative is a 404', function (string $id) {
        $this->get("/initiatives/{$id}")->assertNotFound();
    })->with(['0', 'abc', '999999', '01', str_repeat('9', 18), str_repeat('9', 30)]);

    test('issues are in order: unfinished first, then by priority and age, each once over two pages', function () {
        $add = fn (string $title, IssueStatus $status, IssuePriority $priority, int $daysAgo = 1) => Issue::factory()->inProject($this->hub)->withStatus($status)
            ->create(['title' => $title, 'priority' => $priority, 'created_at' => today()->subDays($daysAgo), 'initiative_id' => $this->initiative->id]);
        $add('Duplicate', IssueStatus::Duplicate, IssuePriority::Urgent);
        $add('Canceled', IssueStatus::Canceled, IssuePriority::Urgent);
        $add('Done, none', IssueStatus::Done, IssuePriority::None);
        $add('Done, low', IssueStatus::Done, IssuePriority::Low);
        $add('None', IssueStatus::InProgress, IssuePriority::None, 9);
        $add('High, newer', IssueStatus::Todo, IssuePriority::High, 1);
        $add('High, older', IssueStatus::Triage, IssuePriority::High, 2);
        $tied = collect(range(1, 44))->map(fn (int $number) => $add("Tied {$number}", IssueStatus::Backlog, IssuePriority::Low)->title)->all();
        $titles = fn (Testable $page): array => shownTexts($page, '#initiative-issues li a');

        $page = initiativePage($this->initiative);
        $first = $titles($page);
        $second = $titles($page->call('setPage', 2));

        expect($first)->toHaveCount(50)
            ->and([...$first, ...$second])->toBe(['High, older', 'High, newer', ...$tied, 'None', 'Done, low', 'Done, none', 'Canceled', 'Duplicate'])
            ->and(shownTexts($this->get("/initiatives/{$this->initiative->id}?page=99")->assertOk()->getContent(), '#initiative-issues li a'))->toBe($second);
    });

    test('it runs the same number of queries however many issues there are', function () {
        $queries = function (int $add): int {
            Issue::factory()->count($add)->inProject($this->hub)->create(['initiative_id' => $this->initiative->id]);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get("/initiatives/{$this->initiative->id}")->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $withTwo = $queries(2);

        expect($withTwo)->toBeGreaterThan(0)->and($queries(38))->toBe($withTwo);
    });
});

describe('who made it and what has changed', function () {
    beforeEach(function () {
        $this->program = Program::factory()->create(['name' => 'Robin Robot']);
        $this->made = app(CreateInitiative::class)->handle($this->program, $this->hub, 'Roof', 'Fix it.', description: "Climb.\nOld end.");
    });

    test('it says who made it and when, under the status', function (Closure $actor, string $shown) {
        $initiative = Initiative::factory()->inProject($this->hub)
            ->when($actor->call($this), fn (InitiativeFactory $factory, Actor $actor) => $factory->by($actor))
            ->create(['name' => 'Shed', 'created_at' => now()->subDays(12)]);

        $html = $this->get("/initiatives/{$initiative->id}")->assertOk()->getContent();

        expect(shownTexts($html, '#created-by'))->toBe([$shown])
            ->and(shownTexts($html, '#created-by time'))->toBe(['1 week ago'])
            ->and(shownTexts($html, '#created-by i'))->toBe([]);
    })->with([
        'a person' => [fn () => User::factory()->create(['name' => 'Rae <i>Member</i>']), 'Created by Rae <i>Member</i> · 1 week ago'],
        'a program' => [fn () => $this->program, 'Created by Robin Robot Program · 1 week ago'],
        'nobody known' => [fn () => null, "Created 1 week ago. Who created it isn't known."],
    ]);

    test('the history and the changes come after the issues, and neither is read until it is opened', function () {
        DB::enableQueryLog();
        $html = $this->get("/initiatives/{$this->made->id}")->assertOk()->assertSeeInOrder(['No issues.', 'Description history', 'Changes'])->getContent();
        DB::disableQueryLog();

        $read = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => preg_match('/description_versions|initiative_changes/', $query) === 1);
        expect($read)->toBeEmpty()
            ->and(shownTexts($html, '#toggle-changes[aria-expanded="false"], #toggle-description-history[aria-expanded="false"]'))
            ->toBe(['Description history', 'Changes']);
    });

    test('the changes open and close, newest first, with their HTML as text', function () {
        $page = initiativePage($this->made)->call('toggleChanges')->assertSee('No changes yet.');
        $this->travel(1)->minutes();
        $page->call('setStatus', 'in_progress');
        $this->travel(1)->minutes();
        app(UpdateInitiative::class)->handle($this->program, $this->made->refresh(), $this->made->textFingerprint(), '<i>Tiles</i>', null, 'Two.');
        $page->call('$refresh');

        expect(array_map(fn (string $row): string => preg_replace('/ · .*$/', '', $row), shownTexts($page, 'section ul li')))->toBe([
            'Robin Robot Program changed the summary from “Fix it.” to “none”',
            'Robin Robot Program changed the name from “Roof” to “<i>Tiles</i>”',
            'Robin Robot Program edited the description (version 2)',
            'Ada Member changed the status from “Backlog” to “In Progress”',
        ])
            ->and(shownTexts($page, 'section li time'))->toHaveCount(4)
            ->and(shownTexts($page, 'section li i'))->toBe([])
            ->and(issueDocument($page)->querySelector('#toggle-changes')->getAttribute('aria-expanded'))->toBe('true');

        $page->call('toggleChanges')->assertDontSee('edited the description');
    });

    test('it says when there are more changes than are shown', function () {
        InitiativeChange::query()->insert(array_map(fn (int $number): array => [
            'initiative_id' => $this->made->id, 'field' => 'name', 'new_value' => "Name {$number}",
            'actor_type' => 'user', 'actor_id' => $this->person->id, 'created_at' => now(),
        ], range(1, 101)));

        $page = initiativePage($this->made)->call('toggleChanges')->assertSee('Only the newest 100 changes are shown.');
        expect(shownTexts($page, 'section li'))->toHaveCount(100);
    });

    test('saving keeps who is signed in, and tells the history only of a new description', function () {
        initiativeEditor($this->made)->set('name', 'Tiles')->call('save')->assertDispatched('initiative-closed')->assertNotDispatched('description-saved');
        initiativeEditor($this->made)->set('text', 'Two.')->call('save')->assertDispatched('initiative-closed')->assertDispatched('description-saved');

        expect($this->made->fieldChanges()->sole()->actor->is($this->person))->toBeTrue()
            ->and($this->made->latestDescriptionVersion()->sole()->actor->is($this->person))->toBeTrue();
    });

    test('closing tells the history of a description someone else saved meanwhile', function (string $close) {
        $page = initiativeEditor($this->made);
        app(UpdateInitiative::class)->handle($this->program, $this->made->refresh(), $this->made->textFingerprint(), 'Roof', 'Fix it.', 'Theirs.');

        $page->call($close)->assertSet('closed', true)->assertDispatched('description-saved');
    })->with(['save', 'discard']);

    test('it runs the same number of queries however many changes and versions there are, by whoever', function () {
        $queries = function (int $add): int {
            foreach (range(1, $add) as $number) {
                foreach ([User::factory()->create(), Program::factory()->create()] as $actor) {
                    app(UpdateInitiative::class)->handle($actor, $this->made->refresh(), $this->made->textFingerprint(), fake()->unique()->sentence(), null, fake()->unique()->sentence());
                }
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            initiativePage($this->made->fresh())->call('toggleChanges');
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $withTwo = $queries(1);

        expect($withTwo)->toBeGreaterThan(0)->and($queries(10))->toBe($withTwo);
    });
});

describe('the status', function () {
    test('the menu saves it and says so, and the issues never change it', function () {
        Issue::factory()->inProject($this->hub)->withStatus(IssueStatus::Done)->create(['initiative_id' => $this->initiative->id]);
        $page = initiativePage($this->initiative)->assertSee('100%');
        expect(shownTexts($page, '[aria-current="true"]'))->toBe(['Backlog']);

        $page->call('setStatus', 'in_progress');

        expectToast($page, 'Status changed to In Progress.');
        expect(shownTexts($page, '[aria-current="true"]'))->toBe(['In Progress'])
            ->and($this->initiative->fresh()->status)->toBe(InitiativeStatus::InProgress);
    });

    test('anything that is not another status changes nothing', function (mixed $value) {
        initiativePage($this->initiative)->call('setStatus', $value)->assertOk()->call('setStatus')->assertOk()->assertNotDispatched('toast-show');

        expect($this->initiative->fresh()->status)->toBe(InitiativeStatus::Backlog);
    })->with([
        'the same' => ['backlog'], 'nothing' => [null], 'an array' => [['planned']], 'nested arrays' => [[[['a' => 'planned']]]],
        'an unknown one' => ['done'], 'a null byte' => ["planned\0"], 'a number' => [1], 'true' => [true],
    ]);
});

describe('opening and closing the editor', function () {
    test('Edit opens it with the focus on the name, and closing puts the focus back and shows what is saved', function () {
        $page = initiativePage($this->initiative)->call('edit')->assertSet('editing', true)
            ->assertSeeLivewire('initiative-editor')->assertJs("document.getElementById('initiative-name')?.focus()");
        expect(issueDocument($page)->querySelector('#edit-initiative'))->toBeNull()
            ->and(shownTexts($page, 'h1'))->toBe(['Edit initiative']);

        ($this->editElsewhere)(['name' => 'Finding']);
        $page->dispatch('initiative-closed')->assertSet('editing', false)->assertDontSeeLivewire('initiative-editor')
            ->assertJs('(title) => { document.title = title }', 'Finding - '.config('app.name'))
            ->assertJs("document.getElementById('edit-initiative')?.focus()");
        expect(shownTexts($page, 'h1'))->toBe(['Finding']);
    });

    test('it opens on the saved texts, even from a page that is out of date', function () {
        $stale = Initiative::query()->findOrFail($this->initiative->id);
        ($this->editElsewhere)(['name' => 'Finding', 'summary' => null]);

        initiativeEditor($stale)->assertSet('name', 'Finding')->assertSet('summary', '')->assertSet('text', "Dig **here**.\n\nPlant it.")
            ->set('text', 'New.')->call('save')->assertSet('closed', true);
        expect(($this->savedTexts)())->toBe(['Finding', null, 'New.']);
    });

    test('the browser cannot set what the page keeps', function (string $property, mixed $value) {
        expect(fn () => initiativePage($this->initiative)->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
    })->with([['editing', true], ['initiative', 1], ['showingChanges', true]]);
});

describe('saving', function () {
    test('the three texts are saved, and the editor closes', function () {
        $page = initiativeEditor($this->initiative)->set('name', ' Finding ')->set('summary', 'Find it.')->set('text', "Look.\r\n")
            ->call('save')->assertHasNoErrors()->assertSet('closed', true)->assertDispatched('initiative-closed');

        expectToast($page, 'Initiative saved.');
        expect(($this->savedTexts)())->toBe(['Finding', 'Find it.', 'Look.']);

        $page->set('text', 'Late.')->call('save');
        expect(($this->savedTexts)()[2])->toBe('Look.');
    });

    test('with nothing changed it only closes, whatever has been saved since', function () {
        $page = initiativeEditor($this->initiative)->set('name', ' The <i>garden</i>')->set('text', "Dig **here**.\r\n\r\nPlant it.\n");
        ($this->editElsewhere)(['description' => 'Theirs.']);

        $page->call('save')->assertSet('closed', true)->assertDispatched('initiative-closed')->assertNotDispatched('toast-show');
        expect(($this->savedTexts)()[2])->toBe('Theirs.');
    });

    test('discarding saves nothing and closes, and works again once closed', function () {
        initiativeEditor($this->initiative)->set('text', 'Other.')->call('discard')->assertSet('closed', true)
            ->call('save')->call('discard')->assertDispatched('initiative-closed');

        expect(($this->savedTexts)()[2])->toBe("Dig **here**.\n\nPlant it.");
    });

    test('a refused field gets the reason and the focus, and everything typed stays', function (string $property, string $value, string $field, string $message, string $focus) {
        Initiative::factory()->inProject($this->hub)->create(['name' => 'Roof']);
        $page = initiativeEditor($this->initiative)->set('name', 'Mine')->set('summary', 'Mine.')->set('text', 'Mine too.')->set($property, $value);
        $kept = fn (): array => $page->instance()->except('initiative'); // A model that hasn't been used yet isn't loaded.
        $before = $kept();

        $page->call('save')->assertHasErrors($field)->assertSee($message)->assertJs("document.getElementById('{$focus}')?.focus()");

        expect($kept())->toEqual($before)
            ->and(issueDocument($page)->getElementById($focus))->not->toBeNull()
            ->and(($this->savedTexts)()[2])->toBe("Dig **here**.\n\nPlant it.");

        $page->set($property, 'Better')->call('save')->assertHasNoErrors()->assertSet('closed', true);
    })->with([
        'no name' => ['name', " \0", 'name', 'The name field is required.', 'initiative-name'],
        'a name too long' => ['name', str_repeat('a', 256), 'name', 'must not be greater than 255 characters', 'initiative-name'],
        'a name taken, in another case' => ['name', 'ROOF', 'name', 'HUB already has an initiative called ROOF.', 'initiative-name'],
        'a summary too long' => ['summary', str_repeat('a', 256), 'summary', 'must not be greater than 255 characters', 'initiative-summary'],
        'a summary of two lines' => ['summary', "One\nTwo", 'summary', 'A summary is one line.', 'initiative-summary'],
    ]);
});

describe('an out-of-date edit', function () {
    beforeEach(function () {
        $this->fingerprint = fn (): string => $this->initiative->fresh()->textFingerprint();
    });

    test('it is refused, showing what is saved beside what is typed, and can then be saved over it', function () {
        $page = initiativeEditor($this->initiative)->set('text', "Dig **there**.\n\nPlant it.");
        ($this->editElsewhere)(['name' => 'Their <i>name</i>', 'summary' => null, 'description' => "Dig **here**.\n\nWater it."]);

        $page->call('save')->assertSet('closed', false)->assertNotDispatched('initiative-closed')->assertNotDispatched('toast-show')
            ->assertSee('This initiative changed while you were editing.')->assertSee("Yours hasn't been saved. It's still below.")
            ->assertSet('text', "Dig **there**.\n\nPlant it.")
            ->assertJs("document.getElementById('initiative-changed')?.focus()");
        expect(shownTexts($page, '#saved-name, #saved-summary'))->toBe(['Their <i>name</i>', 'No summary'])
            ->and(shownTexts($page, '.removed > div'))->toBe(['Dig **here**.', 'Water it.'])
            ->and(shownTexts($page, '.added > div'))->toBe(['Dig **there**.', 'Plant it.'])
            ->and(shownTexts($page, 'button'))->toBe(['Save mine over it', 'Discard mine', 'Write', 'Preview', 'Attach files', 'Keep editing', 'Discard']);

        $this->travel(2)->seconds();
        $page->call('save')->assertSet('closed', false);
        expect(($this->savedTexts)()[0])->toBe('Their <i>name</i>');

        $page->call('saveOver', ($this->fingerprint)())->assertSet('closed', true);
        expectToast($page, 'Initiative saved.');
        expect(($this->savedTexts)())->toBe(['The <i>garden</i>', 'Tidy <i>it</i>.', "Dig **there**.\n\nPlant it."]);
    });

    test('only what differs is shown', function () {
        $page = initiativeEditor($this->initiative)->set('name', 'Mine');
        ($this->editElsewhere)(['name' => 'Theirs']);

        expect(shownTexts($page->call('save'), '#saved-name, #saved-summary'))->toBe(['Theirs']);
        $page->assertSee('No differences.');
    });

    test('discarding keeps theirs', function () {
        $page = initiativeEditor($this->initiative)->set('text', 'Mine.');
        ($this->editElsewhere)(['description' => 'Theirs.']);

        $page->call('save')->call('discard')->assertSet('closed', true)->assertDispatched('initiative-closed');
        expect(($this->savedTexts)()[2])->toBe('Theirs.');
    });

    test('a third edit is shown before it can be saved over', function () {
        $page = initiativeEditor($this->initiative)->set('text', 'Mine.');
        ($this->editElsewhere)(['description' => 'Second.']);
        $page->call('save');
        $second = ($this->fingerprint)();
        ($this->editElsewhere)(['description' => 'Third.']);
        $this->travel(2)->seconds();

        // What's shown stays what the button names until it's pressed.
        expect(shownTexts($page->call('preview')->call('write'), '.removed > div'))->toBe(['Second.']);

        $page->call('saveOver', $second)->assertSet('closed', false)->assertJs("document.getElementById('initiative-changed')?.focus()");
        expect(shownTexts($page, '.removed > div'))->toBe(['Third.']);

        $this->travel(2)->seconds();
        $page->call('saveOver', $second)->assertSet('closed', false);
        expect(($this->savedTexts)()[2])->toBe('Third.');

        $page->call('saveOver', ($this->fingerprint)())->assertSet('closed', true);
        expect(($this->savedTexts)()[2])->toBe('Mine.');
    });

    test('a press within a second of it being shown is ignored', function () {
        $this->freezeTime();
        $page = initiativeEditor($this->initiative)->set('text', 'Mine.');
        ($this->editElsewhere)(['description' => 'Theirs.']);
        $page->call('save')->call('saveOver', ($this->fingerprint)())->assertSet('closed', false);
        $this->travel(999)->milliseconds();
        $page->call('saveOver', ($this->fingerprint)())->assertSet('closed', false);
        expect(($this->savedTexts)()[2])->toBe('Theirs.');

        $this->travel(1)->milliseconds();
        $page->call('saveOver', ($this->fingerprint)())->assertSet('closed', true);
        expect(($this->savedTexts)()[2])->toBe('Mine.');
    });

    test('a name refused while it is shown can be put right and saved over it', function () {
        Initiative::factory()->inProject($this->hub)->create(['name' => 'Roof']);
        $page = initiativeEditor($this->initiative)->set('name', 'Mine');
        ($this->editElsewhere)(['name' => 'Theirs']);
        $page->call('save');
        $this->travel(2)->seconds();

        $page->set('name', 'roof')->call('saveOver', ($this->fingerprint)())->assertHasErrors('name')->assertSee('Save mine over it')
            ->set('name', 'Mine')->call('saveOver', ($this->fingerprint)())->assertHasNoErrors()->assertSet('closed', true);
        expect(($this->savedTexts)()[0])->toBe('Mine');
    });

    test('only the fingerprint shown saves over it', function (mixed $shown) {
        $page = initiativeEditor($this->initiative)->set('text', 'Mine.');
        $opened = ($this->fingerprint)();
        $page->call('saveOver', $shown)->assertOk()->call('saveOver', $opened)->assertOk();
        ($this->editElsewhere)(['description' => 'Theirs.']);
        $page->call('save');
        $this->travel(2)->seconds();
        $page->call('saveOver', $shown)->assertOk()->call('saveOver', $opened)->assertOk()->assertSet('closed', false);

        expect(($this->savedTexts)()[2])->toBe('Theirs.');
    })->with(['nothing' => [null], 'text' => ['x'], 'a number' => [1], 'true' => [true], 'an array' => [['x']], 'nested arrays' => [[[['a' => 1]]]]]);

    test('a status changed meanwhile neither refuses the save nor is undone', function () {
        $page = initiativeEditor($this->initiative)->set('text', 'Mine.');
        app(ChangeInitiativeStatus::class)->handle($this->person, $this->initiative, InitiativeStatus::Completed);

        $page->call('save')->assertSet('closed', true);
        expect($this->initiative->fresh())->description->toBe('Mine.')->status->toBe(InitiativeStatus::Completed);
    });
});

describe('what the browser goes by', function () {
    test('the guard covers all three, and only saving stops the typing', function () {
        $page = issueDocument(initiativeEditor($this->initiative));
        $editor = $page->querySelector('[x-data^="markdownEditor"]');
        preg_match("/JSON\.parse\('(.*)'\)/s", $editor->getAttribute('x-data'), $json);

        expect(json_decode(json_decode('"'.$json[1].'"'), true))
            ->toMatchArray(['model' => 'text', 'also' => ['name', 'summary'], 'free' => ['write', 'preview', '$refresh'], 'closable' => true])
            ->and($editor->hasAttribute('x-on:keydown.escape'))->toBeTrue();

        foreach (['name', 'summary', 'description'] as $field) {
            expect($editor->querySelector("#initiative-{$field}")->getAttribute('x-bind:readonly'))->toBe('readOnly()');
        }
    });

    test('the box says whether anything differs from what was opened', function () {
        $changed = fn (Testable $page): string => issueDocument($page)->querySelector('[x-data^="markdownEditor"]')->getAttribute('data-changed');
        $page = initiativeEditor($this->initiative);

        expect($changed($page))->toBe('false')
            ->and($changed($page->set('text', "Dig **here**.\r\n\r\nPlant it. ")))->toBe('false')
            ->and($changed($page->set('name', 'Mine')))->toBe('true')
            ->and($changed($page->set('name', 'The <i>garden</i>')->set('summary', '')))->toBe('true')
            ->and($changed($page->set('summary', 'Tidy <i>it</i>.')->set('text', 'Mine.')))->toBe('true');
    });
});

describe('forged requests to the editor', function () {
    test('wrong types and keys change nothing', function (array $updates) {
        $page = initiativeEditor($this->initiative)->set('text', 'Mine.');
        $before = ($this->savedTexts)();

        $page->update(updates: $updates)->assertOk();
        $page->call('preview')->assertOk()->call('save')->assertOk()->assertSet('closed', false);

        expect(($this->savedTexts)())->toBe($before);
    })->with([
        'arrays' => [['name' => ['a'], 'summary' => ['b'], 'text' => [['c']]]],
        'null' => [['name' => null, 'summary' => null, 'text' => null]],
        'numbers' => [['name' => 5, 'summary' => 1.5, 'text' => true]],
        'a key below each' => [['name.0' => 'a', 'summary.x.y' => 'b', 'text.x' => 'c']],
        'a value and a key below it' => [['name' => 'a', 'name.0' => 'b', 'text' => 'c', 'text.0.d' => 'e']],
        'null and a key below it' => [['summary' => null, 'summary.0' => 'b']],
        'only the summary' => [['summary' => ['a']]],
    ]);

    test('the browser cannot set what it keeps', function (string $property, mixed $value) {
        expect(fn () => initiativeEditor($this->initiative)->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
    })->with([
        ['initiative', 1], ['opened', 'x'], ['version', 1], ['newer', null], ['newer.name', 'x'], ['newerShownAt', 0], ['previewing', true], ['closed', true],
    ]);
});

<?php

use App\Enums\InitiativeStatus;
use App\Models\Initiative;
use App\Models\Project;
use App\Models\User;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->hub = Project::factory()->create(['name' => 'Hub', 'key' => 'HUB']);
    $this->shed = Project::factory()->create(['name' => 'Shed', 'key' => 'SHED']);
    $this->actingAs(User::factory()->create());
});

/**
 * The form, opened at an address with this query.
 *
 * @param  array<string, mixed>  $query
 */
function newInitiativePage(array $query = ['project' => 'HUB']): Testable
{
    return Livewire::withQueryParams($query)->test('pages::new-initiative');
}

const GO_TO_INITIATIVE = "(url) => { \$el.setAttribute('wire:effects', '{}'); Livewire.navigate(url) }";

describe('creating', function () {
    test('a name alone makes one in the backlog', function () {
        $page = newInitiativePage()->set('name', '  Garden ')->call('create')->assertHasNoErrors();

        expectToast($page, 'Garden created.');
        expect(Initiative::query()->sole()->only(['project_id', 'name', 'summary', 'status', 'description']))->toBe([
            'project_id' => $this->hub->id, 'name' => 'Garden', 'summary' => null, 'status' => InitiativeStatus::Backlog, 'description' => null,
        ]);
    });

    test('whoever is signed in is who made it', function () {
        newInitiativePage()->set('name', 'Garden')->set('text', 'Dig.')->call('create')->assertHasNoErrors();

        $initiative = Initiative::query()->sole();
        expect($initiative->actor->is(auth()->user()))->toBeTrue()
            ->and($initiative->descriptionVersions()->sole()->actor->is(auth()->user()))->toBeTrue();
    });

    test('every field is kept', function () {
        newInitiativePage([])->call('setProject', $this->shed->id)->set('name', 'Garden')->set('summary', 'Tidy it.')->set('text', "Dig **here**.\r\n")
            ->call('setStatus', 'planned')->call('create')->assertHasNoErrors();

        expect(Initiative::query()->sole()->only(['project_id', 'name', 'summary', 'status', 'description']))->toBe([
            'project_id' => $this->shed->id, 'name' => 'Garden', 'summary' => 'Tidy it.', 'status' => InitiativeStatus::Planned, 'description' => 'Dig **here**.',
        ]);
    });

    test('the form gives way to a message and the page goes to the initiative, once however often it is pressed', function () {
        $page = newInitiativePage()->set('name', '<i>Garden</i>')->call('create');
        $initiative = Initiative::query()->sole();
        $page->assertSet('closed', true)->assertJs(GO_TO_INITIATIVE, route('initiatives.show', $initiative))
            ->assertJs("document.getElementById('initiative-created')?.focus()");

        $document = issueDocument($page);
        expect(shownTexts($page, 'h1'))->toBe(['<i>Garden</i> was created.'])
            ->and($document->querySelector('input, textarea, #create-initiative, [x-data^="markdownEditor"]'))->toBeNull()
            ->and(array_map(fn ($link) => $link->getAttribute('href'), iterator_to_array($document->querySelectorAll('a'), false)))
            ->toBe([route('initiatives.show', $initiative), route('initiatives.create')]);

        $page->call('create')->assertNotDispatched('toast-show');
        expect(Initiative::query()->count())->toBe(1);
    });

    test('two presses in one request make one', function () {
        $call = ['method' => 'create', 'params' => [], 'path' => ''];

        newInitiativePage()->update(calls: [$call, $call], updates: ['name' => 'Garden'])->assertOk()->assertHasNoErrors();

        expect(Initiative::query()->count())->toBe(1);
    });
});

describe('the address', function () {
    test('it chooses the project, and where Cancel goes', function (array $query, string $project, array $cancel) {
        $page = newInitiativePage($query)->assertOk();

        expect(shownTexts($page, '#initiative-project'))->toBe([$project])
            ->and(issueDocument($page)->querySelector('#cancel-initiative')->getAttribute('href'))->toBe(route('initiatives', $cancel));
    })->with([
        'nothing' => [[], 'Choose a project', []],
        'a project' => [['project' => ' hub'], 'Hub', ['project' => 'HUB']],
        'an unknown one' => [['project' => 'NOPE'], 'Choose a project', []],
        'an array' => [['project' => ['a' => ['HUB']]], 'Choose a project', []],
        'a null byte' => [['project' => "HU\0B"], 'Choose a project', []],
        'not UTF-8' => [['project' => "\xFF\xFE"], 'Choose a project', []],
    ]);

    test('it fills in nothing else, and opening it makes nothing', function () {
        newInitiativePage(['project' => 'HUB', 'name' => 'Forged', 'summary' => 'Forged', 'text' => 'Forged', 'status' => 'completed'])
            ->assertSet('name', '')->assertSet('summary', '')->assertSet('text', '')->assertSet('status', InitiativeStatus::Backlog);

        $this->get('/initiatives/new?project=HUB&name=Forged')->assertOk();
        expect(Initiative::query()->count())->toBe(0);
    });

    test('the only project there is needs no choosing', function () {
        $this->shed->delete();

        expect(shownTexts(newInitiativePage([]), '#initiative-project'))->toBe(['Hub']);
    });

    test('the focus starts on the project until there is one, then on the name', function (array $query, string $id) {
        $focused = issueDocument(newInitiativePage($query))->querySelectorAll('[autofocus]');

        expect($focused)->toHaveCount(1)->and($focused[0]->id)->toBe($id);
    })->with([[[], 'initiative-project'], [['project' => 'HUB'], 'initiative-name']]);
});

describe('refusals', function () {
    test('each is shown by its field, with the focus on it, and everything stays', function (string $property, string $value, string $message, string $focus) {
        Initiative::factory()->inProject($this->hub)->create(['name' => 'Roof']);
        $page = newInitiativePage()->set('name', 'Garden')->set('summary', 'Tidy it.')->set('text', 'Dig.')->call('setStatus', 'planned')->set($property, $value);
        $before = $page->instance()->all();

        $page->call('create')->assertHasErrors($property)->assertSee($message)->assertJs("document.getElementById('{$focus}')?.focus()")->assertSet('closed', false);

        expect($page->instance()->all())->toEqual($before)
            ->and(issueDocument($page)->getElementById($focus))->not->toBeNull()
            ->and(Initiative::query()->count())->toBe(1);
    })->with([
        'no name' => ['name', " \0", 'The name field is required.', 'initiative-name'],
        'a name too long' => ['name', str_repeat('a', 256), 'must not be greater than 255 characters', 'initiative-name'],
        'a name taken, in another case' => ['name', 'ROOF', 'HUB already has an initiative called ROOF.', 'initiative-name'],
        'a summary too long' => ['summary', str_repeat('a', 256), 'must not be greater than 255 characters', 'initiative-summary'],
        'a summary of two lines' => ['summary', "One\nTwo", 'A summary is one line.', 'initiative-summary'],
    ]);

    test('no project is refused, and the reason goes once one is chosen', function () {
        $page = newInitiativePage([])->set('name', 'Garden')->call('create')->assertHasErrors('project')->assertSee('Choose a project.')
            ->assertJs("document.getElementById('initiative-project')?.focus()");
        expect(Initiative::query()->count())->toBe(0);

        $page->call('setProject', $this->hub->id)->assertHasNoErrors()->call('create')->assertHasNoErrors();
        expect(Initiative::query()->sole()->project_id)->toBe($this->hub->id);
    });

    test('a name taken in one project can be used in another', function () {
        Initiative::factory()->inProject($this->hub)->create(['name' => 'Garden']);

        newInitiativePage()->set('name', 'Garden')->call('create')->assertHasErrors('name')
            ->call('setProject', $this->shed->id)->assertHasNoErrors()->call('create')->assertHasNoErrors()->assertSet('closed', true);
    });
});

describe('the text', function () {
    test('the preview is what the initiative then shows', function () {
        $page = newInitiativePage()->set('name', 'Garden')->set('text', "\r\n# Plan\r\n\r\n1. Dig\r\n2. Plant\r\n\r\n| a | b |\r\n|---|---|\r\n| 1 | <i>2</i> |\r\n")->call('preview');
        $preview = issueDocument($page)->querySelector('.markdown')->innerHTML;

        $page->call('create')->assertHasNoErrors();

        $shown = issueDocument(Livewire::test('pages::initiative', ['initiative' => Initiative::query()->sole()]))->querySelector('.markdown');
        expect($shown->innerHTML)->toBe($preview)
            ->and($shown->querySelectorAll('table, ol'))->toHaveCount(2);
    });

    test('the form says whether anything is typed, for when Back brings it again', function () {
        $changed = fn (Testable $page): string => issueDocument($page)->querySelector('[x-data^="markdownEditor"]')->getAttribute('data-changed');
        $page = newInitiativePage();

        expect($changed($page->call('setStatus', 'planned')))->toBe('false')
            ->and($changed($page->set('name', 'Garden')))->toBe('true')
            ->and($changed($page->set('name', ' ')->set('text', " \n")))->toBe('false')
            ->and($changed($page->set('summary', 'Tidy it.')))->toBe('true')
            ->and($changed($page->set('summary', '')->set('text', 'Dig.')))->toBe('true');
    });

    test('the editor guards the name and summary too, and only creating stops the typing', function () {
        $page = issueDocument(newInitiativePage());
        $editor = $page->querySelector('[x-data^="markdownEditor"]');
        preg_match("/JSON\.parse\('(.*)'\)/s", $editor->getAttribute('x-data'), $json);
        $options = json_decode(json_decode('"'.$json[1].'"'), true);
        $actions = array_map(
            fn ($element): string => str($element->getAttribute('wire:click'))->before('(')->toString(),
            iterator_to_array($page->querySelectorAll('[wire\:click]'), false),
        );

        expect($options)->toMatchArray(['model' => 'text', 'also' => ['name', 'summary'], 'closable' => false])
            ->and($options['messages']['failed'])->toBe("Something went wrong, so this may not have been saved. What you've typed is still here. If you press Create initiative again and the name is taken, it was saved.")
            ->and(array_values(array_unique(array_diff($actions, $options['free']))))->toBe(['create'])
            ->and($options['free'])->not->toContain('create');

        foreach (['name', 'summary'] as $field) {
            $input = $editor->querySelector("#initiative-{$field}");
            expect($input->getAttribute('x-bind:readonly'))->toBe('readOnly()')
                ->and($input->getAttribute('x-on:keydown.enter'))->toBe('if (! $event.isComposing) { $event.preventDefault(); focusFirst($refs.box, $refs.write) }');
        }
    });
});

describe('forged requests', function () {
    test('wrong types and keys for what is typed make nothing', function (array $updates) {
        $page = newInitiativePage()->set('name', 'Garden');

        $page->update(updates: $updates)->assertOk();
        $page->call('preview')->assertOk()->call('create')->assertOk();

        expect(Initiative::query()->count())->toBe(0);
    })->with([
        'arrays' => [['name' => ['a'], 'summary' => ['b'], 'text' => [['c']]]],
        'null' => [['name' => null, 'summary' => null, 'text' => null]],
        'numbers' => [['name' => 5, 'summary' => 1.5, 'text' => true]],
        'a key below each' => [['name.0' => 'a', 'summary.x.y' => 'b', 'text.x' => 'c']],
        'a value and a key below it' => [['name' => 'a', 'name.0' => 'b', 'text' => 'c', 'text.0.d' => 'e']],
        'only the summary' => [['summary' => ['a']]],
    ]);

    test('arguments that are not one of the choices change nothing', function (mixed $value) {
        $page = newInitiativePage();
        $before = $page->instance()->all();

        foreach (['setProject', 'setStatus'] as $method) {
            $page->call($method, $value)->assertOk()->call($method)->assertOk();
        }

        expect($page->instance()->all())->toEqual($before);
    })->with([
        'nothing' => [null], 'an array' => [['id' => 1]], 'nested arrays' => [[[['planned']]]], 'text' => ["planned\0"], 'a number as text' => ['1'],
        'a fraction' => [1.5], 'true' => [true], 'a number of nothing' => [999_999], 'a negative number' => [-1],
    ]);

    test('the browser cannot set what the page keeps', function (string $property, mixed $value) {
        expect(fn () => newInitiativePage()->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
    })->with([
        ['projectId', 1], ['status', 'completed'], ['previewing', true], ['closed', true], ['created', 1], ['cancelUrl', 'https://example.com'],
    ]);
});

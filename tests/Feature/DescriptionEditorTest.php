<?php

use App\Actions\Issues\ChangeIssueDescription;
use App\Actions\Issues\CreateIssue;
use App\Actions\Markdown\RenderMarkdown;
use App\Models\DescriptionVersion;
use App\Models\Issue;
use App\Models\Program;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->hub = Project::factory()->create(['key' => 'HUB']);
    $this->person = User::factory()->create(['name' => 'Ada Member']);
    $this->program = Program::factory()->create(['name' => 'Robin Robot']);
    $this->issue = app(CreateIssue::class)->handle($this->person, $this->hub, $this->person, 'Mend the gate', "The gate sticks.\n\nOil it.");
    $this->actingAs($this->person);

    $this->editElsewhere = fn (?string $text) => app(ChangeIssueDescription::class)
        ->handle($this->program, $this->issue, $this->issue->currentDescriptionVersion(), $text);
});

function descriptionEditor(Issue $issue): Testable
{
    return Livewire::test('description-editor', ['issue' => $issue]);
}

/**
 * Each version's text, oldest first.
 *
 * @return list<string|null>
 */
function keptTexts(Issue $issue): array
{
    return $issue->descriptionVersions()->pluck('body')->all();
}

describe('opening', function () {
    test('it takes the newest text and its number, even from a page that is out of date', function () {
        $stale = Issue::query()->findOrFail($this->issue->id);
        ($this->editElsewhere)('Paint it.');

        descriptionEditor($stale)->assertSet('text', 'Paint it.')->assertSet('version', 2);
    });

    test('an issue with no versions opens on its text, at 0', function (?string $description, string $text) {
        $issue = Issue::factory()->create(['description' => $description]);

        descriptionEditor($issue)->assertSet('text', $text)->assertSet('version', 0)
            ->set('text', 'New.')->call('save')->assertSet('closed', true);

        expect(keptTexts($issue))->toBe(['New.']);
    })->with(['with a description' => ['Old.', 'Old.'], 'without' => [null, '']]);
});

describe('saving', function () {
    test('one version is added by the person signed in, and the editor closes', function () {
        $page = descriptionEditor($this->issue)->set('text', "The gate squeaks.\0\r\n")->call('save')
            ->assertSet('closed', true)->assertDispatched('description-closed')->assertDispatched('description-saved');

        expectToast($page, 'Description saved.');
        expect($this->issue->fresh()->description)->toBe('The gate squeaks.')
            ->and($this->issue->latestDescriptionVersion()->first()->actor->is($this->person))->toBeTrue();

        $page->call('save');
        expect(DescriptionVersion::query()->count())->toBe(2);
    });

    test('text that comes to the same adds no version, says nothing, and closes', function (string $text) {
        descriptionEditor($this->issue)->set('text', $text)->call('save')
            ->assertSet('closed', true)->assertDispatched('description-closed')
            ->assertNotDispatched('toast-show')->assertNotDispatched('description-saved');

        expect(DescriptionVersion::query()->count())->toBe(1);
    })->with([
        'the same' => ["The gate sticks.\n\nOil it."],
        'other line endings' => ["The gate sticks.\r\n\r\nOil it."],
        'spaces at the ends' => ["\n The gate sticks.\n\nOil it.  \n"],
    ]);

    test('the description can be cleared', function () {
        descriptionEditor($this->issue)->set('text', '')->call('save')->assertSet('closed', true);

        expect($this->issue->fresh()->description)->toBeNull();
    });

    test('discarding saves nothing and closes', function () {
        descriptionEditor($this->issue)->set('text', 'Other.')->call('discard')
            ->assertSet('closed', true)->assertDispatched('description-closed')
            ->call('save');

        expect(DescriptionVersion::query()->count())->toBe(1);
    });
});

describe('the preview', function () {
    test('it is what the page would show, saves nothing, and leaves the text', function () {
        $text = "\n# Gate\n\n+++ Notes\n\nA **note**.\n\n+++\n\n| a | b |\n|---|---|\n| 1 | <i>2</i> |\n";

        $page = descriptionEditor($this->issue)->set('text', $text)->call('preview');

        expect(trim(issueDocument($page)->querySelector('.markdown')->innerHTML))
            ->toBe(trim(issueDocument(Blade::render('<x-markdown :$content />', ['content' => trim($text)]))->querySelector('.markdown')->innerHTML))
            ->and(shownTexts($page, '[aria-pressed="true"]'))->toBe(['Preview'])
            ->and(issueDocument($page)->querySelector('#description-text'))->not->toBeNull()
            ->and(DescriptionVersion::query()->count())->toBe(1);

        $page->call('write')->assertSet('text', $text);
        expect(shownTexts($page, '[aria-pressed="true"]'))->toBe(['Write'])
            ->and(issueDocument($page)->querySelector('.markdown'))->toBeNull();
    });

    test('an issue id in it is a link', function () {
        $page = descriptionEditor($this->issue)->set('text', 'As in HUB-1.')->call('preview');

        $link = issueDocument($page)->querySelector('.markdown a');
        expect($link->getAttribute('href'))->toBe(route('issues.show', 'HUB-1'))
            ->and($link->getAttribute('title'))->toBe('Mend the gate (Triage)');
    });

    test('text too long to format is shown as it was written', function () {
        $page = descriptionEditor($this->issue)->set('text', '**Bold**'.str_repeat('[', RenderMarkdown::MAX_BYTES))->call('preview');

        expect(shownTexts($page, '.markdown strong'))->toBe([])
            ->and(shownTexts($page, '.markdown .as-written')[0])->toStartWith('**Bold**[');
    });

    test('with nothing written it says so', function () {
        descriptionEditor($this->issue)->set('text', " \n")->call('preview')->assertSee('Nothing to preview.');
    });
});

describe('an out-of-date edit', function () {
    test('it is refused with the text kept, showing who changed what, and can then be saved over the newer version', function () {
        $page = descriptionEditor($this->issue)->set('text', "The gate squeaks.\n\nOil it.");
        ($this->editElsewhere)("The gate sticks.\n\nPaint it.");

        $page->call('save')
            ->assertSet('text', "The gate squeaks.\n\nOil it.")->assertSet('closed', false)
            ->assertNotDispatched('description-closed')
            ->assertSeeInOrder(['The description changed while you were editing', 'Robin Robot', 'Program', 'saved version 2,'])
            ->assertJs("document.getElementById('description-changed')?.focus()");
        expect(keptTexts($this->issue))->toHaveCount(2)
            ->and(shownTexts($page, '.removed > div'))->toBe(['Oil it.'])
            ->and(shownTexts($page, '.added > div'))->toBe(['Paint it.'])
            ->and(shownTexts($page, 'button'))->toBe(['Save mine over version 2', 'Discard mine', 'Write', 'Preview', 'Attach files', 'Keep editing', 'Discard']);

        // The second press of a double click on Save.
        $page->call('save');
        expect(keptTexts($this->issue))->toHaveCount(2);

        $this->travel(2)->seconds();
        $page->call('saveOver', 2)->assertSet('closed', true)->assertDispatched('description-saved');
        expectToast($page, 'Description saved.');
        expect(keptTexts($this->issue))->toBe([
            "The gate sticks.\n\nOil it.",
            "The gate sticks.\n\nPaint it.",
            "The gate squeaks.\n\nOil it.",
        ]);
    });

    test('a third change is shown before it can be saved over', function () {
        $page = descriptionEditor($this->issue)->set('text', 'Mine.');
        ($this->editElsewhere)('Second.');
        $page->call('save');
        ($this->editElsewhere)('Third.');
        $this->travel(2)->seconds();

        $page->call('saveOver', 2)->assertSet('newer', 3)->assertSet('text', 'Mine.')->assertSee('Save mine over version 3')
            ->assertJs("document.getElementById('description-changed')?.focus()");
        expect(keptTexts($this->issue))->toHaveCount(3)
            ->and(shownTexts($page, '.added > div'))->toBe(['Third.']);

        $this->travel(2)->seconds();
        $page->call('saveOver', 2)->assertSet('closed', false);
        expect(keptTexts($this->issue))->toHaveCount(3);

        $page->call('saveOver', 3)->assertSet('closed', true);
        expect($this->issue->fresh()->description)->toBe('Mine.');
    });

    test('the second press of a double click cannot save over a version that has only just been shown', function () {
        $this->freezeTime();
        $page = descriptionEditor($this->issue)->set('text', 'Mine.');
        ($this->editElsewhere)('Second.');
        $page->call('save')->call('saveOver', 2)->assertSet('closed', false);
        expect(keptTexts($this->issue))->toHaveCount(2);

        // The first press is refused, and the button then names version 3 by the time of the second.
        $this->travel(1)->minutes();
        ($this->editElsewhere)('Third.');
        $page->call('saveOver', 2)->assertSet('newer', 3)->call('saveOver', 3)->assertSet('closed', false);
        $this->travel(999)->milliseconds();
        $page->call('saveOver', 3)->assertSet('closed', false)->assertSet('text', 'Mine.');
        expect(keptTexts($this->issue))->toHaveCount(3);

        $this->travel(1)->milliseconds();
        $page->call('saveOver', 3)->assertSet('closed', true);
        expect(keptTexts($this->issue))->toHaveCount(4);
    });

    test('closing tells the history when someone else has saved, and only then', function (Closure $close) {
        $close(descriptionEditor($this->issue)->set('text', 'Mine.'))
            ->assertSet('closed', true)->assertNotDispatched('description-saved');

        $page = descriptionEditor($this->issue)->set('text', 'Mine.');
        ($this->editElsewhere)('Theirs.');
        $close($page)->assertSet('closed', true)->assertDispatched('description-saved')->assertDispatched('description-closed');

        expect(keptTexts($this->issue))->toHaveCount(2);
    })->with([
        'cancelled' => [fn (Testable $page) => $page->call('discard')],
        'discarded after a refused save' => [function (Testable $page) {
            // With nobody else's version, this would save instead.
            if ($page->get('issue')->currentDescriptionVersion() > 1) {
                $page->call('save')->assertSet('newer', 2);
            }

            return $page->call('discard');
        }],
    ]);

    test('with nothing to choose between, it closes and shows the newest', function (string $text) {
        $page = descriptionEditor($this->issue)->set('text', $text);
        ($this->editElsewhere)('Paint it.');

        $page->call('save')->assertSet('closed', true)->assertDispatched('description-closed');

        expectToast($page, 'The description had changed. This is the newest version.');
        expect(keptTexts($this->issue))->toHaveCount(2);
    })->with([
        'the text is the same as the newest' => ["Paint it.\r\n"],
        'the text was not changed' => ["The gate sticks.\n\nOil it."],
    ]);

    test('only the number of the version shown saves over it', function (mixed $version) {
        $page = descriptionEditor($this->issue)->set('text', 'Mine.');
        $page->call('saveOver', $version)->assertOk();
        ($this->editElsewhere)('Theirs.');
        $page->call('save');
        $this->travel(2)->seconds();
        $page->call('saveOver', $version)->assertOk()->assertSet('closed', false);

        expect(keptTexts($this->issue))->toHaveCount(2);
    })->with([
        'nothing' => [null], 'the version opened' => [1], 'one that does not exist' => [3], 'text' => ['2'],
        'a fraction' => [2.5], 'true' => [true], 'an array' => [[2]], 'nested arrays' => [[[['version' => 2]]]],
    ]);
});

// x-show would show it only after the page has scrolled to it, which leaves it off the screen.
test('the message for a failure is shown by having text', function () {
    $message = issueDocument(descriptionEditor($this->issue))->querySelector('[x-ref="failure"][role="alert"] > p[x-text="failure"]');

    expect($message->hasAttribute('x-show'))->toBeFalse()
        ->and($message->hasAttribute('x-cloak'))->toBeFalse()
        ->and($message->classList->contains('empty:hidden'))->toBeTrue()
        ->and($message->childNodes->length)->toBe(0);
});

/**
 * What the browser goes by when Back brings the editor again, with the text the server last had.
 */
describe('restored by Back', function () {
    beforeEach(function () {
        $this->changed = fn (Testable $page): string => issueDocument($page)->querySelector('[x-data^="markdownEditor"]')->getAttribute('data-changed');
    });

    test('the box says whether its text differs from what was opened', function () {
        $page = descriptionEditor($this->issue);
        expect(($this->changed)($page))->toBe('false')
            ->and(($this->changed)($page->call('preview')))->toBe('false')
            ->and(($this->changed)($page->set('text', "\r\nThe gate sticks.\r\n\r\nOil it. ")->call('preview')))->toBe('false')
            ->and(($this->changed)($page->set('text', 'Mine.')->call('preview')))->toBe('true')
            ->and(($this->changed)($page->call('write')))->toBe('true')
            ->and(($this->changed)($page->set('text', '')->call('preview')))->toBe('true')
            ->and(($this->changed)($page->set('text', "The gate sticks.\n\nOil it.")->call('write')))->toBe('false');
    });

    test('after a refused save its text still counts as changed, and Save keeps to the version it was opened with', function () {
        $page = descriptionEditor($this->issue)->set('text', 'Mine.');
        ($this->editElsewhere)('Theirs.');

        expect(($this->changed)($page->call('save')))->toBe('true');
        $page->assertSet('version', 1)->assertSet('newer', 2);
    });

    test('an issue without a description starts unchanged', function () {
        $page = descriptionEditor(Issue::factory()->create(['description' => null]));

        expect(($this->changed)($page))->toBe('false')
            ->and(($this->changed)($page->set('text', 'New.')->call('preview')))->toBe('true');
    });

    test('an editor that was done with the text tells the page again', function () {
        $page = descriptionEditor($this->issue)->set('text', 'Mine.')->call('save')->assertSet('closed', true);

        $page->call('discard')->assertDispatched('description-closed');
        expect(keptTexts($this->issue))->toHaveCount(2);
    });
});

describe('forged requests', function () {
    test('text of the wrong type changes nothing', function (array $updates) {
        $page = descriptionEditor($this->issue)->set('text', 'Mine.');

        $page->update(updates: $updates)->assertOk();
        $page->call('preview')->assertOk()->call('save')->assertOk()->assertSet('closed', false);
        ($this->editElsewhere)('Theirs.');
        $page->call('save')->assertOk();
        $this->travel(2)->seconds();
        $page->call('saveOver', 2)->assertOk();

        expect(keptTexts($this->issue))->toBe(["The gate sticks.\n\nOil it.", 'Theirs.']);
    })->with([
        'an array' => [['text' => ['a']]],
        'nested arrays' => [['text' => [[['a']]]]],
        'null' => [['text' => null]],
        'a number' => [['text' => 5]],
        'true' => [['text' => true]],
        'a key below it' => [['text.0' => 'a']],
        'a deep key below it' => [['text.x.y' => 'a']],
        'a value and a key below it' => [['text' => 'a', 'text.0' => 'b']],
        'null and a key below it' => [['text' => null, 'text.0' => 'b']],
        'two keys below it' => [['text.0' => 'a', 'text.0.b' => 'c']],
    ]);
});

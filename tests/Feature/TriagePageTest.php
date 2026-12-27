<?php

use App\Actions\Issues\LinkIssues;
use App\Actions\Markdown\RenderMarkdown;
use App\Enums\IssueLinkType;
use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\IssueStatusChange;
use App\Models\Label;
use App\Models\Project;
use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->hub = Project::factory()->create(['name' => 'Hub', 'key' => 'HUB']);
    $this->shed = Project::factory()->create(['name' => 'Shed', 'key' => 'SHED']);
    $this->person = User::factory()->create(['name' => 'Ada Member']);
    $this->actingAs($this->person);
});

/**
 * The titles in the list, in order.
 *
 * @return list<string>
 */
function listedTitles(Testable|string $page): array
{
    $html = $page instanceof Testable ? $page->html() : $page;
    $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    return array_map(
        fn (Element $link): string => trim($link->textContent),
        iterator_to_array($document->querySelectorAll('[data-flux-row] a'), false),
    );
}

/**
 * The text of the toast a component asked for, if any.
 */
function expectToast(Testable $page, string $text): void
{
    $page->assertDispatched('toast-show', fn (string $name, array $params): bool => $params['slots']['text'] === $text);
}

test('every triage issue in every project is listed, newest first, a tie broken by id', function () {
    foreach ([$this->hub, $this->shed, Project::factory()->create()] as $project) {
        foreach (IssueStatus::cases() as $status) {
            Issue::factory()->inProject($project)->withStatus($status)->create(['title' => "Not waiting {$project->id} {$status->value}", 'created_at' => now()->subYear()]);
        }
    }
    Issue::query()->where('status', IssueStatus::Triage)->delete();
    Issue::factory()->inProject($this->hub)->create(['title' => 'Oldest', 'created_at' => now()->subDays(3)]);
    Issue::factory()->inProject($this->shed)->create(['title' => 'Tied, made first', 'created_at' => now()->subDay()]);
    Issue::factory()->inProject($this->hub)->create(['title' => 'Tied, made second', 'created_at' => now()->subDay()]);
    Issue::factory()->inProject($this->shed)->create(['title' => 'Newest', 'created_at' => now()->subHour()]);

    $response = $this->get('/triage')->assertOk();

    expect(listedTitles($response->getContent()))->toBe(['Newest', 'Tied, made second', 'Tied, made first', 'Oldest']);
});

test('the list filters by project, from the box and from the URL, and an unknown key shows all', function () {
    Issue::factory()->inProject($this->hub)->create(['title' => 'In Hub', 'created_at' => now()->subDay()]);
    Issue::factory()->inProject($this->shed)->create(['title' => 'In Shed']);

    $page = Livewire::test('pages::triage')->set('projectKey', 'SHED');
    expect(listedTitles($page))->toBe(['In Shed']);

    $page->set('projectKey', '');
    expect(listedTitles($page))->toBe(['In Shed', 'In Hub']);

    expect(listedTitles($this->get('/triage?project=hub')->getContent()))->toBe(['In Hub'])
        ->and(listedTitles($this->get('/triage?project=NOPE')->getContent()))->toBe(['In Shed', 'In Hub'])
        ->and(listedTitles($this->get('/triage?project[]=HUB')->assertOk()->getContent()))->toBe(['In Shed', 'In Hub']);
});

test('changing the filter goes back to the first page', function () {
    Issue::factory()->count(51)->inProject($this->hub)->create();

    Livewire::test('pages::triage')
        ->call('setPage', 2)
        ->set('projectKey', 'HUB')
        ->assertSet('paginators.page', 1);
});

test("a project's page shows only its own issues and no filter, whatever the URL says", function () {
    Issue::factory()->inProject($this->hub)->create(['title' => 'In Hub']);
    Issue::factory()->inProject($this->shed)->create(['title' => 'In Shed']);

    $response = $this->get('/projects/HUB/triage?project=SHED')->assertOk()->assertDontSee('All projects');

    expect(listedTitles($response->getContent()))->toBe(['In Hub']);
});

test('each triage page has its heading and title', function (string $path, string $heading) {
    $response = $this->get($path)->assertOk();

    $page = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
    expect(trim($page->querySelector('h1')->textContent))->toBe($heading)
        ->and($page->title)->toBe($heading.' - '.config('app.name'));
})->with([
    ['/triage', 'Triage'],
    ['/projects/HUB/triage', 'Hub triage'],
]);

test('a row shows the id, title, project, reporter, labels and how long it has waited, escaped, and links to the issue', function () {
    $this->freezeTime();
    $reporter = User::factory()->create(['name' => '<i>Rae</i> Reporter']);
    $issue = Issue::factory()->inProject($this->shed)->create([
        'title' => '<script>alert(1)</script>',
        'reporter_id' => $reporter->id,
        'created_at' => now()->subDays(3),
    ]);
    $issue->labels()->attach([
        Label::factory()->create(['name' => '<b>Zed</b>'])->id, // Before Alpha by name: `<` sorts first.
        Label::factory()->create(['name' => 'Alpha', 'colour' => '#123ABC'])->id,
    ]);

    $html = $this->get('/triage')->assertOk()->getContent();

    $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $cells = array_map(
        fn (Element $cell): string => trim((string) preg_replace('/\s+/', ' ', $cell->textContent)),
        iterator_to_array($page->querySelectorAll('[data-flux-row] [data-flux-cell]'), false),
    );
    expect(array_slice($cells, 0, 6))->toBe(['SHED-1', '<script>alert(1)</script>', 'Shed', '<i>Rae</i> Reporter', '<b>Zed</b> Alpha', '3 days'])
        ->and($page->querySelector('[data-flux-row] a')->getAttribute('href'))->toBe(route('issues.show', 'SHED-1'))
        ->and($html)->toContain('background-color: #123ABC')
        ->not->toContain('<script>alert(1)</script>')
        ->not->toContain('<i>Rae</i>')
        ->not->toContain('<b>Zed</b>');
});

test('moving an issue takes it off the list and keeps who moved it', function (IssueStatus $status) {
    $issue = Issue::factory()->inProject($this->hub)->by(User::factory()->create())->create(['title' => 'Move me']);
    Issue::factory()->inProject($this->hub)->create(['title' => 'Stay', 'created_at' => now()->subDay()]);

    $page = Livewire::test('pages::triage')
        ->call('move', $issue->id, $status->value)
        ->assertDispatched('triage-changed');

    expectToast($page, "HUB-1 moved to {$status->label()}.");
    $change = IssueStatusChange::query()->sole();
    expect(listedTitles($page))->toBe(['Stay'])
        ->and($issue->fresh()->status)->toBe($status)
        ->and($change->actor->is($this->person))->toBeTrue()
        ->and($change->from_status)->toBe(IssueStatus::Triage)
        ->and($change->to_status)->toBe($status);
})->with([IssueStatus::Backlog, IssueStatus::Todo, IssueStatus::Canceled]);

test('a move to anywhere else changes nothing', function (string $status) {
    $issue = Issue::factory()->inProject($this->hub)->create();

    Livewire::test('pages::triage')->call('move', $issue->id, $status)->assertOk();

    expect($issue->fresh()->status)->toBe(IssueStatus::Triage)
        ->and(IssueStatusChange::query()->count())->toBe(0);
})->with(['done', 'in_progress', 'duplicate', 'nonsense', '']);

test('an issue that has left triage since the list loaded is not moved, and a message says why', function () {
    $issue = Issue::factory()->inProject($this->hub)->create(['title' => 'Gone']);
    $page = Livewire::test('pages::triage');
    $issue->forceFill(['status' => IssueStatus::InProgress])->save();

    $page->call('move', $issue->id, 'backlog')->assertDispatched('triage-changed');

    expectToast($page, "HUB-1 is already in In Progress, so it wasn't moved.");
    expect(listedTitles($page))->toBe([])
        ->and($issue->fresh()->status)->toBe(IssueStatus::InProgress)
        ->and(IssueStatusChange::query()->count())->toBe(0);
});

test('an issue that has left triage is not marked as a duplicate either', function () {
    $issue = Issue::factory()->inProject($this->hub)->create(['title' => 'Gone']);
    $original = Issue::factory()->inProject($this->hub)->withStatus(IssueStatus::Todo)->create();
    $page = Livewire::test('pages::triage')
        ->call('startDuplicate', $issue->id)
        ->set('search', $original->identifier())
        ->set('originalId', (string) $original->id);
    $issue->forceFill(['status' => IssueStatus::InProgress])->save();

    $page->call('markDuplicate')
        ->assertDispatched('triage-changed')
        ->assertDispatched('modal-close')
        ->assertSet('duplicateId', null);

    expectToast($page, "HUB-1 is already in In Progress, so it wasn't moved.");
    expect(listedTitles($page))->toBe([])
        ->and($issue->fresh()->status)->toBe(IssueStatus::InProgress)
        ->and($issue->outgoingLinks()->count())->toBe(0);
});

test('an issue is marked as a duplicate of one found by its id or title', function (string $search) {
    $original = Issue::factory()->inProject($this->shed)->withStatus(IssueStatus::Done)->create(['title' => 'The gate sticks']);
    $issue = Issue::factory()->inProject($this->hub)->create(['title' => 'Gate is stuck']);

    $page = Livewire::test('pages::triage')
        ->call('startDuplicate', $issue->id)
        ->assertDispatched('modal-show')
        ->set('search', $search)
        ->assertSee('SHED-1 The gate sticks')
        ->set('originalId', (string) $original->id)
        ->call('markDuplicate')
        ->assertHasNoErrors()
        ->assertDispatched('modal-close')
        ->assertDispatched('triage-changed')
        ->assertDontSee('Mark HUB-1 as a duplicate');

    expectToast($page, 'HUB-1 moved to Duplicate.');
    $link = $issue->outgoingLinks()->sole();
    $change = IssueStatusChange::query()->sole();
    expect(listedTitles($page))->toBe([])
        ->and($link->type)->toBe(IssueLinkType::DuplicateOf)
        ->and($link->related_issue_id)->toBe($original->id)
        ->and($link->actor->is($this->person))->toBeTrue()
        ->and($issue->fresh()->status)->toBe(IssueStatus::Duplicate)
        ->and($change->actor->is($this->person))->toBeTrue()
        ->and($original->fresh()->status)->toBe(IssueStatus::Done);
})->with(['shed-1', 'gate sticks']);

test('the search leaves out the issue being marked', function () {
    $issue = Issue::factory()->inProject($this->hub)->create(['title' => 'Gate is stuck']);

    Livewire::test('pages::triage')
        ->call('startDuplicate', $issue->id)
        ->set('search', 'gate')
        ->assertSee('No issues match.');
});

test('a choice is kept while the search still finds it, and dropped when it no longer does', function () {
    $original = Issue::factory()->inProject($this->hub)->create(['title' => 'The gate sticks']);
    Issue::factory()->inProject($this->hub)->create(['title' => 'Paint the shed']);
    $issue = Issue::factory()->inProject($this->hub)->create(['title' => 'Gate is stuck']);

    Livewire::test('pages::triage')
        ->call('startDuplicate', $issue->id)
        ->set('search', 'gate')
        ->set('originalId', (string) $original->id)
        ->set('search', 'the gate')
        ->assertSet('originalId', (string) $original->id)
        ->set('search', 'shed')
        ->assertSet('originalId', '');
});

test('new search results are a new radio group, so that Tab can reach them', function () {
    $older = Issue::factory()->inProject($this->hub)->create(['title' => 'The gate sticks', 'created_at' => now()->subDay()]);
    $newer = Issue::factory()->inProject($this->hub)->create(['title' => 'Paint the gate']);
    $issue = Issue::factory()->inProject($this->hub)->create(['title' => 'Gate is stuck']);

    Livewire::test('pages::triage')
        ->call('startDuplicate', $issue->id)
        ->set('search', 'gate')
        ->assertSeeHtml('wire:key="matches-'.$newer->id.'-'.$older->id.'"')
        ->set('search', 'sticks')
        ->assertSeeHtml('wire:key="matches-'.$older->id.'"')
        ->assertSeeHtml('?._focusable.focus(false)');
});

test('confirming with no original chosen shows why in the box', function (string $originalId) {
    $issue = Issue::factory()->inProject($this->hub)->create();

    Livewire::test('pages::triage')
        ->call('startDuplicate', $issue->id)
        ->set('originalId', $originalId)
        ->call('markDuplicate')
        ->assertHasErrors('originalId')
        ->assertSee("Say which issue it's a duplicate of.")
        ->assertNotDispatched('modal-close')
        ->assertSet('duplicateId', $issue->id);

    expect($issue->fresh()->status)->toBe(IssueStatus::Triage);
})->with(['', 'nonsense', '999999']);

test("an original that isn't in the results on screen isn't linked to", function (string $search) {
    $original = Issue::factory()->inProject($this->hub)->create(['title' => 'The gate sticks']);
    Issue::factory()->inProject($this->hub)->create(['title' => 'Paint the shed']);
    $issue = Issue::factory()->inProject($this->hub)->create(['title' => 'Gate is stuck']);

    Livewire::test('pages::triage')
        ->call('startDuplicate', $issue->id)
        ->set('search', $search)
        ->set('originalId', (string) $original->id)
        ->call('markDuplicate')
        ->assertHasErrors('originalId')
        ->assertSee("Say which issue it's a duplicate of.")
        ->assertSet('originalId', '')
        ->assertNotDispatched('modal-close')
        ->assertSet('duplicateId', $issue->id);

    expect($issue->fresh()->status)->toBe(IssueStatus::Triage)
        ->and($issue->outgoingLinks()->count())->toBe(0)
        ->and(IssueStatusChange::query()->count())->toBe(0);
})->with(['another search' => 'shed', 'a blank search' => '']);

test('an original that would make a loop shows why in the box, and nothing changes', function () {
    $issue = Issue::factory()->inProject($this->hub)->create();
    $duplicate = Issue::factory()->inProject($this->hub)->create();
    app(LinkIssues::class)->handle($this->person, $duplicate, IssueLinkType::DuplicateOf, $issue);

    Livewire::test('pages::triage')
        ->call('startDuplicate', $issue->id)
        ->set('search', $duplicate->identifier())
        ->set('originalId', (string) $duplicate->id)
        ->call('markDuplicate')
        ->assertHasErrors('link')
        ->assertSee("HUB-2 is already a duplicate of HUB-1, directly or through other issues, so HUB-1 can't be a duplicate of it.")
        ->assertNotDispatched('modal-close');

    expect($issue->fresh()->status)->toBe(IssueStatus::Triage)
        ->and($issue->outgoingLinks()->count())->toBe(0);
});

test('the duplicate box has no submit button, which would lose the focus when disabled during a request', function () {
    $issue = Issue::factory()->inProject($this->hub)->create();

    $html = Livewire::test('pages::triage')->call('startDuplicate', $issue->id)->html();

    expect($html)->toMatch('/<button type="button"[^>]*wire:click="markDuplicate"/')
        ->not->toContain('type="submit"');
});

test('51 issues make two pages, and moving the only one on the second shows the first', function () {
    $last = Issue::factory()->inProject($this->hub)->create(['created_at' => now()->subDay()]);
    Issue::factory()->count(50)->inProject($this->hub)->create();

    $page = Livewire::test('pages::triage');
    expect(listedTitles($page))->toHaveCount(50);

    $page->call('setPage', 2);
    expect(listedTitles($page))->toBe([$last->title]);

    $page->call('move', $last->id, 'backlog')->assertSet('paginators.page', 1);
    expect(listedTitles($page))->toHaveCount(50);
});

test('an empty list says so', function () {
    $this->get('/triage')->assertOk()->assertSee('Nothing in triage.');
});

test('the pages run the same number of queries however many issues there are', function (string $path) {
    $make = fn (int $count) => Issue::factory()
        ->count($count)
        ->inProject($this->hub)
        ->create()
        ->each(fn (Issue $issue) => $issue->labels()->attach(Label::factory()->create(['name' => "Label {$issue->id}"])));
    $queries = function () use ($path): int {
        DB::flushQueryLog();
        $this->get($path)->assertOk();

        return count(DB::getQueryLog());
    };
    DB::enableQueryLog();

    $make(2);
    $withTwo = $queries();
    $make(38);
    $withForty = $queries();

    expect($withTwo)->toBeGreaterThan(0)
        ->and($withForty)->toBe($withTwo);
})->with(['/triage', '/projects/HUB/triage']);

test('an issue page shows the title and the rendered description', function () {
    Issue::factory()->inProject($this->hub)->create(['title' => 'Mend <b>the</b> gate', 'description' => 'It **sticks**.']);

    $response = $this->get('/issues/hub-1')->assertOk()->assertSee('Mend <b>the</b> gate')->assertSee("The rest of this page isn't built yet.");

    $page = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
    expect($page->title)->toBe('HUB-1 Mend <b>the</b> gate - '.config('app.name'))
        ->and(trim($page->querySelector('.markdown strong')->textContent))->toBe('sticks');
});

test('an issue page with no description says so', function () {
    Issue::factory()->inProject($this->hub)->create(['description' => null]);

    $this->get('/issues/HUB-1')->assertOk()->assertSee('No description.');
});

test('an issue page shows a description too long to format as it was written', function () {
    $description = str_repeat('[', RenderMarkdown::MAX_BYTES).'<script>alert(1)</script> the end';
    Issue::factory()->inProject($this->hub)->create(['description' => $description]);

    $response = $this->get('/issues/HUB-1')->assertOk()->assertSee('This text is too long to format');

    $page = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
    expect($page->querySelector('.markdown .as-written')->textContent)->toBe($description);
});

test('an issue that does not exist is a 404', function (string $identifier) {
    $this->get("/issues/{$identifier}")->assertNotFound();
})->with(['HUB-99', 'NOPE-1', 'nonsense', 'HUB-99999999999999999999']);

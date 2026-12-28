<?php

use App\Enums\InitiativeStatus;
use App\Enums\IssueStatus;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->hub = Project::factory()->create(['name' => 'Hub', 'key' => 'HUB']);
    $this->shed = Project::factory()->create(['name' => 'A shed', 'key' => 'SHED']);
    $this->actingAs(User::factory()->create());
});

/**
 * An initiative in each status, in Hub and in the shed, named by its status.
 */
function makeAnInitiativeInEachStatus(Project $hub, Project $shed): void
{
    foreach (InitiativeStatus::cases() as $status) {
        Initiative::factory()->inProject($hub)->withStatus($status)->create(['name' => $status->label()]);
        Initiative::factory()->inProject($shed)->withStatus($status)->create(['name' => "Shed {$status->label()}"]);
    }
}

$unfinished = ['Shed In Progress', 'Shed Planned', 'Shed Backlog', 'In Progress', 'Planned', 'Backlog'];

test('the unfinished ones are listed, by project, then status, then name', function () use ($unfinished) {
    makeAnInitiativeInEachStatus($this->hub, $this->shed);

    expect(listedTitles($this->get('/initiatives')->assertOk()->getContent()))->toBe($unfinished);

    Initiative::factory()->inProject($this->hub)->withStatus(InitiativeStatus::Planned)->create(['name' => 'A plan']);
    expect(listedTitles($this->get('/initiatives?project=HUB')->getContent()))->toBe(['In Progress', 'A plan', 'Planned', 'Backlog']);
});

test('the pills show exactly the statuses chosen, and clearing them brings the unfinished ones back', function () use ($unfinished) {
    makeAnInitiativeInEachStatus($this->hub, $this->shed);
    $page = Livewire::test('pages::initiatives');

    foreach (InitiativeStatus::cases() as $status) {
        expect(listedTitles($page->set('statuses', [$status->value])))->toBe(["Shed {$status->label()}", $status->label()]);
    }

    expect(listedTitles($page->set('statuses', ['canceled', 'completed', 'backlog'])->set('projectKey', 'HUB')))->toBe(['Backlog', 'Completed', 'Canceled'])
        ->and(listedTitles($page->call('clearStatuses')->assertSet('statuses', [])))->toBe(['In Progress', 'Planned', 'Backlog'])
        ->and(listedTitles($page->set('projectKey', '')))->toBe($unfinished);
});

test('the URL chooses the project and the statuses', function (string $query, array $names) {
    makeAnInitiativeInEachStatus($this->hub, $this->shed);

    expect(listedTitles($this->get("/initiatives?{$query}")->assertOk()->getContent()))->toBe($names);
})->with([
    'a project' => ['project=hub', ['In Progress', 'Planned', 'Backlog']],
    'a status' => ['status[0]=completed', ['Shed Completed', 'Completed']],
    'both' => ['project=SHED&status[0]=completed&status[1]=planned', ['Shed Planned', 'Shed Completed']],
    'a known status among unknown ones' => ['status[0]=nope&status[1]=completed&status[2]=completed', ['Shed Completed', 'Completed']],
]);

test('a URL holding anything else gives the default list', function (string $query) use ($unfinished) {
    makeAnInitiativeInEachStatus($this->hub, $this->shed);

    expect(listedTitles($this->get("/initiatives?{$query}")->assertOk()->getContent()))->toBe($unfinished);
})->with([
    'unknown values' => 'status[0]=nope&project=NOPE',
    'nested values' => 'status[0][0]=completed&project[0][0]=HUB',
    'not a list' => 'status=completed&project[]=HUB',
    'odd types' => 'status=true&project=5&page[]=2',
    'empty values' => 'status=&project=',
    'not UTF-8' => 'status[0]=%FF&project=%FF%FE',
    'null bytes' => 'status[0]=comp%00leted&project=HU%00B',
]);

test('the browser can send anything without an error', function (array $updates) use ($unfinished) {
    makeAnInitiativeInEachStatus($this->hub, $this->shed);

    $page = Livewire::test('pages::initiatives')->update(updates: $updates)->assertOk()->assertSet('projectKey', '')->assertSet('statuses', []);

    expect(listedTitles($page))->toBe($unfinished);
})->with([
    'a string for the statuses' => [['statuses' => 'completed']],
    'nested statuses' => [['statuses' => [['completed'], null, 5, true]]],
    'a key inside the statuses' => [['statuses.0.value' => 'completed']],
    'a long list' => [['statuses' => array_fill(0, 2000, 'nope')]],
    'a list for the project' => [['projectKey' => ['HUB']]],
    'a number for the project' => [['projectKey' => 7]],
    'nothing for the project' => [['projectKey' => null]],
    'a key inside the project' => [['projectKey.value' => 'HUB']],
    'a project and a key inside it' => [['projectKey' => 'HUB', 'projectKey.value' => 'HUB']],
    'nothing and a key inside it' => [['projectKey' => null, 'projectKey.0.a' => 'HUB']],
]);

test('a key below statuses that are not a list, set in the same request, is no error', function (mixed $value) {
    makeAnInitiativeInEachStatus($this->hub, $this->shed);

    $page = Livewire::test('pages::initiatives')->update(updates: ['statuses' => $value, 'statuses.0' => 'completed'])
        ->assertOk()->assertSet('statuses', ['completed']);

    expect(listedTitles($page))->toBe(['Shed Completed', 'Completed']);
})->with(['a string' => ['x'], 'nothing' => [null]]);

test('a row shows its fields, escaped, and links to the initiative', function () {
    $garden = Initiative::factory()->inProject($this->hub)->withStatus(InitiativeStatus::InProgress)->create(['name' => '<em>Garden</em>', 'summary' => '<b>Tidy</b> it.']);
    Initiative::factory()->inProject($this->hub)->create(['name' => 'Roof', 'summary' => null]);
    foreach ([IssueStatus::Done, IssueStatus::Done, IssueStatus::Todo, IssueStatus::Canceled, IssueStatus::Duplicate] as $status) {
        Issue::factory()->inProject($this->hub)->withStatus($status)->create(['initiative_id' => $garden->id]);
    }

    $html = $this->get('/initiatives')->assertOk()->getContent();
    $page = issueDocument($html);

    expect(shownTexts($html, '[data-flux-cell]'))->toBe([
        '<em>Garden</em> <b>Tidy</b> it.', 'Hub', 'In Progress', '66% 2 of 3',
        'Roof', 'Hub', 'Backlog', '– No issues to count',
    ])
        ->and($page->querySelector('[data-flux-row] a')->getAttribute('href'))->toBe(route('initiatives.show', $garden))
        ->and($page->querySelectorAll('[data-flux-row] em, [data-flux-row] b'))->toHaveCount(0)
        ->and(shownTexts($html, 'h1'))->toBe(['Initiatives'])
        ->and($page->title)->toBe('Initiatives - '.config('app.name'));
});

test('New initiative starts one in the project filtered to', function () {
    $link = fn ($page): string => issueDocument($page)->querySelector('#new-initiative')->getAttribute('href');
    $page = Livewire::test('pages::initiatives');

    expect($link($page))->toBe(route('initiatives.create'))
        ->and($link($page->set('projectKey', 'HUB')))->toBe(route('initiatives.create', ['project' => 'HUB']));
});

test('an empty list says whether statuses are chosen, and keeps the filters', function () {
    $this->get('/initiatives')->assertOk()->assertSee('No unfinished initiatives.')->assertSee('Clear')->assertSee('All projects');

    $this->get('/initiatives?status[0]=completed')->assertOk()->assertSee('No initiatives with these statuses.')->assertSee('Clear');
});

test('changing a filter goes back to the first page', function (Closure $change) {
    Initiative::factory()->count(51)->inProject($this->hub)->create();

    $page = Livewire::test('pages::initiatives')->set('statuses', ['backlog'])->call('setPage', 2)->assertSet('paginators.page', 2);

    $change($page)->assertSet('paginators.page', 1);
})->with([
    'a pill' => [fn ($page) => $page->set('statuses', ['backlog', 'planned'])],
    'Clear' => [fn ($page) => $page->call('clearStatuses')],
    'the project' => [fn ($page) => $page->set('projectKey', 'HUB')],
]);

test('initiatives over two pages are each listed once, and a page past the last shows the last', function () {
    $names = Initiative::factory()->count(51)->inProject($this->hub)
        ->sequence(fn ($sequence) => ['name' => sprintf('Initiative %02d', $sequence->index)])->create()->pluck('name')->all();

    $page = Livewire::test('pages::initiatives');
    $first = listedTitles($page);
    $second = listedTitles($page->call('setPage', 2));

    expect($first)->toHaveCount(50)
        ->and([...$first, ...$second])->toBe($names)
        ->and(listedTitles($this->get('/initiatives?page=99')->assertOk()->getContent()))->toBe($second);
});

test('the page runs the same number of queries however many initiatives there are', function () {
    $make = fn (int $count) => Initiative::factory()->count($count)->inProject($this->hub)->create()
        ->each(fn (Initiative $initiative) => Issue::factory()->inProject($this->hub)->create(['initiative_id' => $initiative->id]));
    $queries = function (): int {
        DB::flushQueryLog();
        $this->get('/initiatives')->assertOk();

        return count(DB::getQueryLog());
    };
    DB::enableQueryLog();

    $make(2);
    $withTwo = $queries();
    $make(38);

    expect($withTwo)->toBeGreaterThan(0)->and($queries())->toBe($withTwo);
});

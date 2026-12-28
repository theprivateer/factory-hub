<?php

use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    $this->hub = Project::factory()->create(['name' => 'Hub', 'key' => 'HUB']);
    $this->shed = Project::factory()->create(['name' => 'A shed', 'key' => 'SHED']);
    $this->actingAs(User::factory()->create());
});

/**
 * A todo issue in Hub and a finished one in the shed, both about a kettle.
 */
function makeTwoKettles(Project $hub, Project $shed): void
{
    Issue::factory()->inProject($hub)->withStatus(IssueStatus::Todo)->create(['title' => 'Kettle in the hub']);
    Issue::factory()->inProject($shed)->withStatus(IssueStatus::Done)->create(['title' => 'Kettle in the shed']);
}

/**
 * What the search field holds.
 */
function searchFieldOf(mixed $page): ?string
{
    return issueDocument($page)->querySelector('input[name="q"]')->getAttribute('value');
}

/**
 * The filters a new search would take with it.
 *
 * @return list<array{string, string}>
 */
function filtersInTheForm(mixed $page): array
{
    return array_map(
        fn ($input): array => [$input->getAttribute('name'), $input->getAttribute('value')],
        iterator_to_array(issueDocument($page)->querySelectorAll('form[role="search"] input[type="hidden"]'), false),
    );
}

test('an empty search page says what can be searched for, with the field focused', function (string $path) {
    makeTwoKettles($this->hub, $this->shed);

    $response = $this->get($path)->assertOk()->assertSee("Search titles, descriptions and comments, or type an issue's id.");
    $page = issueDocument($response->getContent());
    $field = $page->querySelector('input[name="q"]');

    expect($page->title)->toBe('Search - '.config('app.name'))
        ->and($field->hasAttribute('autofocus'))->toBeTrue()
        ->and($field->getAttribute('maxlength'))->toBe('200')
        ->and($field->getAttribute('aria-label'))->toBe('Search issues')
        ->and($page->querySelectorAll('[data-flux-row]'))->toHaveCount(0)
        ->and($page->querySelector('form[role="search"]')->getAttribute('action'))->toBe(route('search'))
        ->and($page->querySelector('form[role="search"]')->getAttribute('method'))->toBe('get');
})->with(['/search', '/search?q=', '/search?q=%20%20']);

test('a result shows its id, title, project and status, escaped', function () {
    $this->shed->update(['name' => '<b>Shed</b>']);
    Issue::factory()->inProject($this->shed)->withStatus(IssueStatus::InProgress)->create(['title' => 'Kettle <em>leak</em>']);

    $html = $this->get('/search?q=kettle')->assertOk()->getContent();
    $page = issueDocument($html);

    expect(shownTexts($html, '[data-flux-cell]'))->toBe(['SHED-1', 'Kettle <em>leak</em>', '<b>Shed</b>', 'In Progress'])
        ->and($page->querySelector('[data-flux-row] a')->getAttribute('href'))->toBe(route('issues.show', 'SHED-1'))
        ->and($page->querySelectorAll('[data-flux-row] em, [data-flux-row] b'))->toHaveCount(0)
        ->and(searchFieldOf($html))->toBe('kettle')
        ->and($page->querySelector('input[name="q"]')->hasAttribute('autofocus'))->toBeFalse();
});

test('a search that finds nothing says so', function (string $query) {
    makeTwoKettles($this->hub, $this->shed);

    $this->get("/search?q={$query}")->assertOk()->assertSee('No issues match.');
})->with(['giraffe', 'HUB-99', '!!!', 'the']);

test('an id that does not exist is searched for as words', function () {
    Issue::factory()->inProject($this->hub)->create(['title' => 'Follows HUB-99']);

    expect(listedTitles($this->get('/search?q=HUB-99')->getContent()))->toBe(['Follows HUB-99']);
});

test('an id goes straight to its issue, whatever the filters', function (string $query) {
    makeTwoKettles($this->hub, $this->shed);

    $this->get("/search?{$query}")->assertRedirect(route('issues.show', 'SHED-1'));
})->with([
    'as written' => 'q=SHED-1',
    'any case, with spaces' => 'q=%20shed-1%20',
    'filters that leave it out' => 'q=SHED-1&project=HUB&status[0]=todo',
]);

test('the address filters the results, and the filters go with the next search', function () {
    makeTwoKettles($this->hub, $this->shed);

    $all = $this->get('/search?q=kettle')->getContent();
    $filtered = $this->get('/search?q=kettle&project=shed&status[0]=done&status[1]=todo')->getContent();

    expect(listedTitles($all))->toHaveCount(2)
        ->and(filtersInTheForm($all))->toBe([])
        ->and(listedTitles($filtered))->toBe(['Kettle in the shed'])
        ->and(filtersInTheForm($filtered))->toBe([['project', 'SHED'], ['status[]', 'done'], ['status[]', 'todo']])
        ->and(searchFieldOf($filtered))->toBe('kettle');
});

test('the pills and the project filter the results, and Clear shows every status again', function () {
    makeTwoKettles($this->hub, $this->shed);
    $page = Livewire::withQueryParams(['q' => 'kettle'])->test('pages::search');

    expect(listedTitles($page->set('statuses', ['done'])))->toBe(['Kettle in the shed'])
        ->and(filtersInTheForm($page))->toBe([['status[]', 'done']])
        ->and(listedTitles($page->set('projectKey', 'HUB')))->toBe([])
        ->and(listedTitles($page->call('clearStatuses')->assertSet('statuses', [])))->toBe(['Kettle in the hub'])
        ->and(filtersInTheForm($page))->toBe([['project', 'HUB']])
        ->and(searchFieldOf($page))->toBe('kettle');
});

test('words that Livewire would read as something else are kept as typed', function (string $text) {
    Issue::factory()->inProject($this->hub)->create(['title' => "About {$text} here"]);

    $html = $this->get('/search?q='.urlencode($text))->assertOk()->getContent();

    expect(searchFieldOf($html))->toBe($text)
        ->and(listedTitles($html))->toBe(["About {$text} here"]);
})->with(['true', 'null', '2026', '1e5', '1.50', '["kettle"]']);

test('a long text in the address is cut', function () {
    expect(searchFieldOf($this->get('/search?q='.str_repeat('a', 500))->assertOk()->getContent()))->toBe(str_repeat('a', 200));
});

test('a bad address does no harm', function (string $query) {
    makeTwoKettles($this->hub, $this->shed);

    $this->get("/search?{$query}")->assertOk();
})->with([
    'a list to search for' => 'q[]=x',
    'nested lists' => 'q[a][b]=x&project[0][0]=HUB&status[0][0]=done',
    'not UTF-8' => 'q=%FF&project=%FF&status[0]=%FF',
    'null bytes' => 'q=%00&project=HU%00B&status[0]=do%00ne',
    'an unknown project and status' => 'q=kettle&project=NOPE&status[0]=nope',
    'odd types' => 'q=kettle&status=true&project=5&page[]=2',
]);

test('unknown filters in the address are dropped', function () {
    makeTwoKettles($this->hub, $this->shed);

    $html = $this->get('/search?q=kettle&project=NOPE&status[0]=nope')->getContent();

    expect(listedTitles($html))->toHaveCount(2)->and(filtersInTheForm($html))->toBe([]);
});

test('the browser can send any filters without an error', function (array $updates) {
    makeTwoKettles($this->hub, $this->shed);

    $page = Livewire::withQueryParams(['q' => 'kettle'])->test('pages::search')
        ->update(updates: $updates)->assertOk()->assertSet('projectKey', '')->assertSet('statuses', []);

    expect(listedTitles($page))->toHaveCount(2);
})->with([
    'a string for the statuses' => [['statuses' => 'done']],
    'nested statuses' => [['statuses' => [['done'], null, 5, true]]],
    'a key inside the statuses' => [['statuses.0.value' => 'done']],
    'a list for the project' => [['projectKey' => ['HUB']]],
    'a number for the project' => [['projectKey' => 7]],
    'a key inside the project' => [['projectKey.value' => 'HUB']],
    'nothing and a key inside it' => [['projectKey' => null, 'projectKey.0.a' => 'HUB']],
]);

test('a key below statuses that are not a list, set in the same request, is no error', function (mixed $value) {
    makeTwoKettles($this->hub, $this->shed);

    $page = Livewire::withQueryParams(['q' => 'kettle'])->test('pages::search')
        ->update(updates: ['statuses' => $value, 'statuses.0' => 'done'])->assertOk()->assertSet('statuses', ['done']);

    expect(listedTitles($page))->toBe(['Kettle in the shed']);
})->with(['a string' => ['x'], 'nothing' => [null]]);

test('the browser cannot change what is searched for', function (string $key, mixed $value) {
    $page = Livewire::withQueryParams(['q' => 'kettle'])->test('pages::search');

    expect(fn () => $page->update(updates: [$key => $value]))->toThrow(CannotUpdateLockedPropertyException::class);
})->with([
    'a text' => ['q', 'giraffe'],
    'a list' => ['q', ['giraffe']],
    'a key inside it' => ['q.0', 'giraffe'],
]);

test('results over two pages, a page past the last, and a change of filter', function () {
    Issue::factory()->count(51)->inProject($this->hub)->create(['title' => 'Kettle']);

    $page = Livewire::withQueryParams(['q' => 'kettle'])->test('pages::search');
    $first = listedTitles($page);
    $second = listedTitles($page->call('setPage', 2));

    expect($first)->toHaveCount(50)
        ->and($second)->toHaveCount(1)
        ->and(listedTitles($this->get('/search?q=kettle&page=99')->assertOk()->getContent()))->toHaveCount(1);

    $page->set('projectKey', 'HUB')->assertSet('paginators.page', 1);
});

test('the page runs the same number of queries however many results there are', function () {
    $make = fn (int $count) => Issue::factory()->count($count)->sequence(['project_id' => $this->hub->id], ['project_id' => $this->shed->id])
        ->create(['title' => 'Kettle']);
    $queries = function (): int {
        DB::flushQueryLog();
        $this->get('/search?q=kettle')->assertOk();

        return count(DB::getQueryLog());
    };
    DB::enableQueryLog();

    $make(2);
    $withTwo = $queries();
    $make(38);

    expect($withTwo)->toBeGreaterThan(0)->and($queries())->toBe($withTwo);
});

<?php

use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\Label;
use App\Models\Project;
use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->hub = Project::factory()->create(['name' => 'Hub', 'key' => 'HUB']);
    $this->actingAs(User::factory()->create());
});

/**
 * An issue in each status, in Hub and in another project, titled by its status. A minute apart, so they list in the
 * statuses' order.
 */
function makeAnIssueInEachStatus(Project $hub): void
{
    $other = Project::factory()->create();

    foreach (IssueStatus::cases() as $index => $status) {
        $created = now()->subDay()->addMinutes($index);
        Issue::factory()->inProject($hub)->withStatus($status)->create(['title' => $status->label(), 'created_at' => $created]);
        Issue::factory()->inProject($other)->withStatus($status)->create(['title' => "Elsewhere {$status->value}", 'created_at' => $created]);
    }
}

$open = ['Triage', 'Backlog', 'Todo', 'In Progress', 'In Review'];

test("only this project's open issues are listed, Triage included", function () use ($open) {
    makeAnIssueInEachStatus($this->hub);

    expect(listedTitles($this->get('/projects/HUB')->assertOk()->getContent()))->toBe($open);
});

test('the pills show exactly the statuses chosen, and clearing them brings the open ones back', function () use ($open) {
    makeAnIssueInEachStatus($this->hub);

    $page = Livewire::test('pages::project-issues', ['project' => $this->hub])->set('statuses', ['done']);
    expect(listedTitles($page))->toBe(['Done']);

    $page->set('statuses', ['done', 'todo', 'duplicate']);
    expect(listedTitles($page))->toBe(['Todo', 'Done', 'Duplicate']);
    $page->assertSet('statuses', ['done', 'todo', 'duplicate']);

    $page->call('clearStatuses')->assertSet('statuses', []);
    expect(listedTitles($page))->toBe($open);

    $page->set('statuses', ['canceled'])->set('statuses', []);
    expect(listedTitles($page))->toBe($open);
});

test('the URL chooses the statuses', function (string $query, array $titles) {
    makeAnIssueInEachStatus($this->hub);

    expect(listedTitles($this->get("/projects/HUB?{$query}")->assertOk()->getContent()))->toBe($titles);
})->with([
    'one' => ['status[0]=done', ['Done']],
    'several' => ['status[0]=in_progress&status[1]=todo', ['Todo', 'In Progress']],
    'a known one among unknown ones' => ['status[0]=nope&status[1]=done&status[2]=done', ['Done']],
]);

test('a URL holding anything else gives the default list', function (string $query) use ($open) {
    makeAnIssueInEachStatus($this->hub);

    expect(listedTitles($this->get("/projects/HUB?{$query}")->assertOk()->getContent()))->toBe($open);
})->with([
    'unknown values' => 'status[0]=nope&sort=nope',
    'nested values' => 'status[0][0]=done&sort[0][0]=newest',
    'not a list' => 'status=done&sort[]=newest',
    'odd types' => 'status=true&sort=5&page[]=2',
    'empty values' => 'status=&sort=',
]);

test('the browser can send anything without an error', function (string $property, mixed $value) use ($open) {
    makeAnIssueInEachStatus($this->hub);

    $page = Livewire::test('pages::project-issues', ['project' => $this->hub])->set($property, $value)->assertOk();

    expect(listedTitles($page))->toBe($open);
})->with([
    'a string for the statuses' => ['statuses', 'done'],
    'nested statuses' => ['statuses', [['done'], null, 5, true]],
    'a key inside the statuses' => ['statuses.0.value', 'done'],
    'a long list' => ['statuses', array_fill(0, 2000, 'nope')],
    'a list for the sort' => ['sort', ['newest']],
    'a number for the sort' => ['sort', 7],
    'nothing for the sort' => ['sort', null],
    'a key inside the sort' => ['sort.value', 'newest'],
]);

test('a key below a value that is not a list, set in the same request, is no error', function (string $property, mixed $value, string $key, string $chosen, array $statuses, array $titles) {
    makeAnIssueInEachStatus($this->hub);

    // One `set()` for each would be two requests, and the first would be cleaned before the second arrived.
    $page = Livewire::test('pages::project-issues', ['project' => $this->hub])
        ->update(updates: [$property => $value, $key => $chosen])
        ->assertOk()
        ->assertSet('statuses', $statuses)
        ->assertSet('sort', 'priority');

    expect(listedTitles($page))->toBe($titles);
})->with([
    'a string for the statuses' => ['statuses', 'x', 'statuses.0', 'done', ['done'], ['Done']],
    'nothing for the statuses' => ['statuses', null, 'statuses.0', 'done', ['done'], ['Done']],
    'a string for the sort' => ['sort', 'x', 'sort.value', 'newest', [], $open],
    'nothing for the sort' => ['sort', null, 'sort.value', 'newest', [], $open],
]);

test('a key below a chosen status empties the filter without an error', function () use ($open) {
    makeAnIssueInEachStatus($this->hub);

    $page = Livewire::test('pages::project-issues', ['project' => $this->hub])
        ->set('statuses', ['done'])
        ->set('statuses.0.value', 'todo')
        ->assertOk()
        ->assertSet('statuses', []);

    expect(listedTitles($page))->toBe($open);
});

test('by priority, Urgent comes first and No priority last, then the oldest, then the lowest id', function () {
    $make = fn (string $title, IssuePriority $priority, int $daysAgo) => Issue::factory()->inProject($this->hub)->create([
        'title' => $title,
        'priority' => $priority,
        'created_at' => today()->subDays($daysAgo),
    ]);
    $make('None, old', IssuePriority::None, 9);
    $make('Low', IssuePriority::Low, 8);
    $make('High, newer', IssuePriority::High, 1);
    $make('Urgent', IssuePriority::Urgent, 2);
    $make('Medium', IssuePriority::Medium, 7);
    $make('High, older', IssuePriority::High, 3);
    $make('High, older, made later', IssuePriority::High, 3);
    $make('None, newer', IssuePriority::None, 1);

    expect(listedTitles($this->get('/projects/HUB')->getContent()))->toBe([
        'Urgent', 'High, older', 'High, older, made later', 'High, newer', 'Medium', 'Low', 'None, old', 'None, newer',
    ]);
});

test('newest and recently updated order by their own times, a tie broken by the highest id', function (string $sort, array $titles) {
    $make = fn (string $title, int $createdDaysAgo, int $updatedDaysAgo) => Issue::factory()->inProject($this->hub)->create([
        'title' => $title,
        'priority' => IssuePriority::Urgent,
        'created_at' => today()->subDays($createdDaysAgo),
        'updated_at' => today()->subDays($updatedDaysAgo),
    ]);
    $make('A', 9, 1);
    $make('B', 5, 3);
    $make('C', 5, 3);
    $make('D', 7, 2);

    expect(listedTitles($this->get("/projects/HUB?sort={$sort}")->getContent()))->toBe($titles);

    $page = Livewire::test('pages::project-issues', ['project' => $this->hub])->set('sort', $sort)->assertSet('sort', $sort);
    expect(listedTitles($page))->toBe($titles);
})->with([
    'newest' => ['newest', ['C', 'B', 'D', 'A']],
    'recently updated' => ['updated', ['A', 'D', 'C', 'B']],
]);

test('changing the statuses or the sort goes back to the first page', function (Closure $change) {
    Issue::factory()->count(51)->inProject($this->hub)->create();

    $page = Livewire::test('pages::project-issues', ['project' => $this->hub])
        ->set('statuses', ['triage'])
        ->call('setPage', 2)
        ->assertSet('paginators.page', 2);

    $change($page)->assertSet('paginators.page', 1);
})->with([
    'a pill' => [fn ($page) => $page->set('statuses', ['triage', 'todo'])],
    'Clear' => [fn ($page) => $page->call('clearStatuses')],
    'the sort' => [fn ($page) => $page->set('sort', 'newest')],
]);

test('tied issues over two pages are each listed once, and a page past the last shows the last', function () {
    $issues = Issue::factory()->count(51)->inProject($this->hub)->sequence(fn ($sequence) => ['title' => "Issue {$sequence->index}"])
        ->create(['created_at' => today()]);

    $page = Livewire::test('pages::project-issues', ['project' => $this->hub]);
    $first = listedTitles($page);
    $second = listedTitles($page->call('setPage', 2));

    expect($first)->toHaveCount(50)
        ->and([...$first, ...$second])->toBe($issues->pluck('title')->all())
        ->and(listedTitles($this->get('/projects/HUB?page=99')->assertOk()->getContent()))->toBe($second);
});

test('a row shows its seven fields, escaped, and links to the issue', function () {
    $initiative = Initiative::factory()->create(['project_id' => $this->hub->id, 'name' => '<em>Plan</em>']);
    $issue = Issue::factory()->inProject($this->hub)->withStatus(IssueStatus::InReview)->create([
        'title' => '<script>alert(1)</script>',
        'priority' => IssuePriority::High,
        'reporter_id' => User::factory()->create(['name' => '<i>Rae</i> Reporter'])->id,
        'initiative_id' => $initiative->id,
    ]);
    $issue->labels()->attach([
        Label::factory()->create(['name' => '<b>Zed</b>'])->id, // Before Alpha by name: `<` sorts first.
        Label::factory()->create(['name' => 'Alpha', 'colour' => '#123ABC'])->id,
    ]);
    Issue::factory()->inProject($this->hub)->create(['title' => 'Bare', 'reporter_id' => User::factory()->create(['name' => 'Bo'])->id]);

    $html = $this->get('/projects/HUB')->assertOk()->getContent();

    $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $rows = array_map(
        fn (Element $row): array => array_map(
            fn (Element $cell): string => trim((string) preg_replace('/\s+/', ' ', $cell->textContent)),
            iterator_to_array($row->querySelectorAll('[data-flux-cell]'), false),
        ),
        iterator_to_array($page->querySelectorAll('[data-flux-row]'), false),
    );

    expect($rows)->toBe([
        ['HUB-1', '<script>alert(1)</script>', 'In Review', 'High', '<b>Zed</b> Alpha', '<em>Plan</em>', '<i>Rae</i> Reporter'],
        ['HUB-2', 'Bare', 'Triage', 'No priority', '', '', 'Bo'],
    ])
        ->and(array_map(fn (Element $link): string => $link->getAttribute('href'), iterator_to_array($page->querySelectorAll('[data-flux-row] a'), false)))
        ->toBe([route('issues.show', 'HUB-1'), route('initiatives.show', $initiative), route('issues.show', 'HUB-2')])
        ->and($html)->toContain('background-color: #123ABC')
        ->not->toContain('<script>alert(1)</script>')
        ->not->toContain('<em>Plan</em>')
        ->not->toContain('<i>Rae</i>')
        ->not->toContain('<b>Zed</b>');
});

test('New issue starts one in this project', function () {
    expect(issueDocument($this->get('/projects/HUB')->getContent())->querySelector('main a[href*="/issues/new"], [data-flux-main] a[href*="/issues/new"]')->getAttribute('href'))
        ->toBe(route('issues.create', ['project' => 'HUB']));
});

test("Initiatives goes to this project's", function () {
    expect(issueDocument($this->get('/projects/HUB')->getContent())->querySelector('[data-flux-main] a[href*="/initiatives"]')->getAttribute('href'))
        ->toBe(route('initiatives', ['project' => 'HUB']));
});

test('an empty list says whether statuses are chosen, and keeps the filter', function () {
    $this->get('/projects/HUB')->assertOk()->assertSee('No open issues.')->assertSee('Clear');

    $this->get('/projects/HUB?status[0]=done')->assertOk()->assertSee('No issues with these statuses.')->assertSee('Clear');
});

test('the page runs the same number of queries however many issues there are', function () {
    $make = fn (int $count) => Issue::factory()
        ->count($count)
        ->inProject($this->hub)
        ->create()
        ->each(function (Issue $issue) {
            $issue->initiative()->associate(Initiative::factory()->create(['project_id' => $this->hub->id]))->save();
            $issue->labels()->attach(Label::factory()->create(['name' => "Label {$issue->id}"]));
        });
    $queries = function (): int {
        DB::flushQueryLog();
        $this->get('/projects/HUB')->assertOk();

        return count(DB::getQueryLog());
    };
    DB::enableQueryLog();

    $make(2);
    $withTwo = $queries();
    $make(38);
    $withForty = $queries();

    expect($withTwo)->toBeGreaterThan(0)
        ->and($withForty)->toBe($withTwo);
});

test('the page is headed and titled with the project', function () {
    $page = HTMLDocument::createFromString($this->get('/projects/HUB')->assertOk()->getContent(), LIBXML_NOERROR);

    expect(trim($page->querySelector('h1')->textContent))->toBe('Hub issues')
        ->and($page->title)->toBe('Hub issues - '.config('app.name'));
});

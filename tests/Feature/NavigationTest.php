<?php

use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

/**
 * The sidebar's links on a page, in order: where each goes, its text, its count and whether it's marked current.
 *
 * @return list<array{path: string, text: string, count: string|null, current: bool}>
 */
function sidebarLinks(User $user, string $path): array
{
    return sidebarLinksIn(test()->actingAs($user)->get($path)->assertOk()->getContent());
}

/**
 * The same links, read from HTML that holds them.
 *
 * @return list<array{path: string, text: string, count: string|null, current: bool}>
 */
function sidebarLinksIn(string $html): array
{
    $links = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('a[data-flux-sidebar-item]');

    return array_map(fn (Element $link): array => [
        'path' => (string) parse_url($link->getAttribute('href'), PHP_URL_PATH),
        'text' => trim($link->querySelector('[data-content]')->textContent),
        'count' => ($badge = $link->querySelector('[data-flux-navlist-badge]')) ? trim($badge->textContent) : null,
        'current' => $link->hasAttribute('data-current'),
    ], iterator_to_array($links, false));
}

test('a guest is sent to sign in from every page', function (string $path) {
    Project::factory()->create(['key' => 'HUB']);

    $this->get($path)->assertRedirect('/login');
})->with([
    '/',
    '/triage',
    '/projects/HUB',
    '/projects/HUB/triage',
    '/initiatives',
    '/initiatives/new',
    '/initiatives/1',
    '/search',
    '/admin',
    '/issues/HUB-1',
    '/issues/new',
    'a project that does not exist' => '/projects/NOPE',
    'the triage of a project that does not exist' => '/projects/NOPE/triage',
]);

test('every page needs a sign-in unless it is listed here', function () {
    $open = [
        'login',
        'login/{token}',
        'up',
        // Always a 405: an MCP client only posts to it.
        'mcp',
        // How an MCP client finds the sign-in, then the approval page, which sends a guest to sign in itself.
        '.well-known/*',
        'oauth/authorize',
        // The framework's and packages' own.
        'storage/*',
        'flux/*',
        'livewire-*',
        // Hub's files: the signed URL is the protection, so curl can fetch one without signing in.
        'files/{path}',
    ];

    $unprotected = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RegisteredRoute $route): bool => in_array('GET', $route->methods(), true))
        // `auth:…` names the guards, and needs a sign-in just the same. So does the API's group, which takes a token.
        ->reject(fn (RegisteredRoute $route): bool => collect($route->gatherMiddleware())
            ->contains(fn (mixed $middleware): bool => in_array($middleware, ['auth', 'program-auth'], true) || str_starts_with((string) $middleware, 'auth:')))
        ->map(fn (RegisteredRoute $route): string => $route->uri())
        ->reject(fn (string $uri): bool => str($uri)->is($open));

    expect($unprotected->values()->all())->toBe([]);
});

test('Admin opens with its heading, its title and its sections', function () {
    $response = $this->actingAs(User::factory()->admin()->create())->get('/admin')->assertOk();

    expect(shownTexts($response->getContent(), 'h1'))->toBe(['Admin'])
        ->and(shownTexts($response->getContent(), 'main h2, [data-flux-main] h2'))->toBe(['People', 'Programs', 'Connections'])
        ->and(issueDocument($response->getContent())->title)->toBe('Admin - '.config('app.name'));
});

test('the home page goes to triage', function () {
    $this->actingAs(User::factory()->create())->get('/')->assertRedirect('/triage');
});

test('a project that does not exist is a 404', function (string $path) {
    $this->actingAs(User::factory()->create())->get($path)->assertNotFound();
})->with(['/projects/NOPE', '/projects/NOPE/triage']);

test('the sidebar lists every project by name, with its issues and its triage', function () {
    Project::factory()->create(['name' => 'Zebra', 'key' => 'AAA']);
    Project::factory()->create(['name' => 'Apple', 'key' => 'ZZZ']);
    $user = User::factory()->create();

    $links = sidebarLinks($user, '/triage');

    expect(array_map(fn (array $link): array => [$link['path'], $link['text']], $links))->toBe([
        ['/issues/new', 'New issue'],
        ['/triage', 'Triage'],
        ['/initiatives', 'Initiatives'],
        ['/search', 'Search'],
        ['/projects/ZZZ', 'Issues'],
        ['/projects/ZZZ/triage', 'Triage'],
        ['/projects/AAA', 'Issues'],
        ['/projects/AAA/triage', 'Triage'],
    ]);
    $this->get('/triage')->assertSeeInOrder(['Apple', 'Zebra']);
});

test('the sidebar counts only issues in triage, in all and for each project', function () {
    $user = User::factory()->create();
    $apple = Project::factory()->create(['name' => 'Apple', 'key' => 'APP']);
    $mango = Project::factory()->create(['name' => 'Mango', 'key' => 'MAN']);
    $zebra = Project::factory()->create(['name' => 'Zebra', 'key' => 'ZEB']);

    foreach (IssueStatus::cases() as $status) {
        Issue::factory()->inProject($apple)->withStatus($status)->create();
    }
    Issue::factory()->count(2)->inProject($mango)->create();
    Issue::factory()->inProject($zebra)->withStatus(IssueStatus::Done)->create();

    $counts = array_column(sidebarLinks($user, '/triage'), 'count', 'path');

    expect($counts)->toBe([
        '/issues/new' => null,
        '/triage' => '3',
        '/initiatives' => null,
        '/search' => null,
        '/projects/APP' => null,
        '/projects/APP/triage' => '1',
        '/projects/MAN' => null,
        '/projects/MAN/triage' => '2',
        '/projects/ZEB' => null,
        '/projects/ZEB/triage' => null,
    ]);
});

test('triage shows 0 when nothing is waiting', function () {
    Project::factory()->create(['key' => 'HUB']);

    $counts = array_column(sidebarLinks(User::factory()->create(), '/triage'), 'count', 'path');

    expect($counts['/triage'])->toBe('0')
        ->and($counts['/projects/HUB/triage'])->toBeNull();
});

test('a page runs the same number of queries however many projects there are', function () {
    $user = User::factory()->create();
    $queries = function () use ($user): int {
        DB::flushQueryLog();
        $this->actingAs($user)->get('/triage')->assertOk();

        return count(DB::getQueryLog());
    };
    DB::enableQueryLog();

    Project::factory()->count(2)->has(Issue::factory())->create();
    $withTwo = $queries();
    Project::factory()->count(10)->has(Issue::factory())->create();
    $withTwelve = $queries();

    expect($withTwo)->toBeGreaterThan(0)
        ->and($withTwelve)->toBe($withTwo);
});

test('an admin sees Admin and can open it', function () {
    $links = sidebarLinks(User::factory()->admin()->create(), '/admin');

    expect(array_column($links, 'text', 'path'))->toHaveKey('/admin', 'Admin');
});

test('a member does not see Admin and gets a 403', function () {
    $member = User::factory()->member()->create();

    expect(array_column(sidebarLinks($member, '/triage'), 'path'))->not->toContain('/admin');
    $this->actingAs($member)->get('/admin')->assertForbidden();
});

test('only the page being shown is marked current', function (string $path) {
    Project::factory()->create(['name' => 'Hub', 'key' => 'HUB']);
    Project::factory()->create(['name' => 'Hub two', 'key' => 'HUB2']);

    $links = sidebarLinks(User::factory()->admin()->create(), $path);

    expect(array_column(array_filter($links, fn (array $link): bool => $link['current']), 'path'))->toBe([$path]);
})->with([
    '/issues/new',
    '/triage',
    '/projects/HUB',
    '/projects/HUB/triage',
    '/projects/HUB2',
    '/projects/HUB2/triage',
    '/initiatives',
    '/search',
    '/admin',
]);

test("a project's name is escaped", function () {
    Project::factory()->create(['name' => '<script>alert(1)</script>', 'key' => 'HUB']);

    $this->actingAs(User::factory()->create())
        ->get('/projects/HUB')
        ->assertOk()
        ->assertSee('<script>alert(1)</script>')
        ->assertDontSee('<script>alert(1)</script>', escape: false);
});

test('the sidebar counts again after a move, and keeps the current page marked', function () {
    $hub = Project::factory()->create(['name' => 'Hub', 'key' => 'HUB']);
    $issue = Issue::factory()->inProject($hub)->create();
    Issue::factory()->inProject($hub)->create();
    $this->actingAs(User::factory()->create());

    $sidebar = Livewire::test('sidebar-nav', ['current' => 'projects.triage', 'projectId' => $hub->id]);
    expect(sidebarLinksIn($sidebar->html()))->toContain(
        ['path' => '/triage', 'text' => 'Triage', 'count' => '2', 'current' => false],
        ['path' => '/projects/HUB/triage', 'text' => 'Triage', 'count' => '2', 'current' => true],
    );

    $issue->forceFill(['status' => IssueStatus::Backlog])->save();
    $sidebar->dispatch('triage-changed');

    expect(sidebarLinksIn($sidebar->html()))->toContain(
        ['path' => '/triage', 'text' => 'Triage', 'count' => '1', 'current' => false],
        ['path' => '/projects/HUB/triage', 'text' => 'Triage', 'count' => '1', 'current' => true],
    );
});

/**
 * What watchBackAndForward() in app.js relies on: a module runs before DOMContentLoaded, which is when Livewire starts as
 * long as it isn't given a config to start by hand. An async script could run at any time.
 */
test("app.js runs before Livewire starts, and moving between pages doesn't run Livewire again", function () {
    $issue = Issue::factory()->create();
    $html = $this->actingAs(User::factory()->create())->get("/issues/{$issue->identifier()}")->assertOk()->getContent();
    $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    $app = $page->querySelectorAll('head script[type="module"][src*="/app"]');
    expect($app)->toHaveCount(1)
        ->and($app[0]->hasAttribute('async'))->toBeFalse();

    $livewire = $page->querySelectorAll('script[data-update-uri]');
    expect($livewire)->toHaveCount(1)
        ->and($livewire[0]->hasAttribute('async'))->toBeFalse()
        ->and($livewire[0]->hasAttribute('data-navigate-once'))->toBeTrue()
        ->and($html)->not->toContain('livewireScriptConfig');
});

test('the layout shows who is signed in', function () {
    $user = User::factory()->create(['name' => 'Ada Member', 'email' => 'ada@example.com']);

    $this->actingAs($user)->get('/triage')->assertSee('Ada Member')->assertSee('ada@example.com');
});

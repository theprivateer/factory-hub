<?php

use App\Actions\GitHub\FindNamedIssues;
use App\Actions\Markdown\RenderMarkdown;
use App\Models\Issue;
use App\Models\Project;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/**
 * The ids a pull request names, by its title, body or branch.
 *
 * @return list<string>
 */
function namedBy(string $title = '', ?string $body = null, string $branch = 'main'): array
{
    return app(FindNamedIssues::class)->identifiers($title, $body, $branch)['named'];
}

/**
 * The ids it says it fixes.
 *
 * @return list<string>
 */
function fixedBy(string $title = '', ?string $body = null, string $branch = 'main'): array
{
    return app(FindNamedIssues::class)->identifiers($title, $body, $branch)['fixed'];
}

test("a branch that starts as an issue's does names it", function (string $branch, array $named) {
    expect(namedBy(branch: $branch))->toBe($named);
})->with([
    'with a slug' => ['feature/hub-5-the-kettle-leaks', ['HUB-5']],
    'capitals and no slug' => ['feature/HUB-5', ['HUB-5']],
    'any case' => ['Feature/Hub-5-x', ['HUB-5']],
    'a longer number is its own' => ['feature/hub-55-x', ['HUB-55']],
    'only the first id' => ['feature/hub-5-and-hub-6', ['HUB-5']],
    'no feature/' => ['hub-5-x', []],
    'another folder' => ['fix/hub-5-x', []],
    'a folder before it' => ['sam/feature/hub-5-x', []],
    'letters after the number' => ['feature/hub-5x', []],
    'a leading zero' => ['feature/hub-05-x', []],
    'something else after the number' => ['feature/hub-5.txt', []],
    'an underscore' => ['feature/hub-5_x', []],
]);

test('a title names an id in capitals that is not part of something longer', function (string $title, array $named) {
    expect(namedBy($title))->toBe($named);
})->with([
    'alone' => ['HUB-5', ['HUB-5']],
    'as the factory writes it' => ['HUB-5: Stop the leak', ['HUB-5']],
    'two' => ['HUB-5 and HUB-6.', ['HUB-5', 'HUB-6']],
    'one twice' => ['HUB-5, HUB-5', ['HUB-5']],
    'a longer number' => ['HUB-55', ['HUB-55']],
    'lower case' => ['hub-5', []],
    'after another part' => ['P-HUB-5', []],
    'a file name' => ['HUB-5.txt', []],
    'a branch name' => ['feature/HUB-5-x', []],
    'an address' => ['https://hub.example.com/issues/HUB-5', []],
    // The title is plain text, so nothing in it is read as Markdown.
    'in backticks' => ['`HUB-5`', ['HUB-5']],
    'an escape' => ['HUB\-5', []],
]);

test("a body's text is read as Markdown, as Hub's own text is", function (string $body, array $named) {
    expect(namedBy(body: $body))->toBe($named);
})->with([
    'text' => ['Fixes HUB-5.', ['HUB-5']],
    'a list and a quote' => ["- HUB-5\n\n> HUB-6", ['HUB-5', 'HUB-6']],
    'a table' => ["| a |\n|---|\n| HUB-5 |", ['HUB-5']],
    "a link's text" => ['[HUB-5](https://example.com)', ['HUB-5']],
    "an image's description" => ['![HUB-5](https://example.com/a.png)', ['HUB-5']],
    'emphasis around it' => ['_HUB-5_ and **HUB-6**', ['HUB-5', 'HUB-6']],
    'emphasis inside it' => ['HUB-**5** and **HUB**-6', []],
    'an escape inside it' => ['HUB\-5', ['HUB-5']],
    'an entity inside it' => ['HUB&#45;5', ['HUB-5']],
    'after collapsed HTML' => ["<details><summary>Notes</summary>\n\nHUB-5\n\n</details>", ['HUB-5']],
    'inline code' => ['`HUB-5`', []],
    'a fenced block' => ["```\nHUB-5\n```", []],
    'an indented block' => ['    HUB-5', []],
    'an HTML block' => ['<div>HUB-5</div>', []],
    'an HTML comment' => ["<!--\n\nHUB-5\n\n-->", []],
    'an HTML comment in a line' => ['Text <!-- HUB-5 --> text', []],
    "a link's address" => ['[the issue](https://hub.example.com/issues/HUB-5)', []],
    'a bare address' => ['See https://hub.example.com/issues/HUB-5', []],
    'lower case' => ['hub-5', []],
    'part of something longer' => ['P-HUB-5, HUB-5.txt and feature/HUB-5-x', []],
]);

test("the branch's, the title's and the body's ids are each given once", function () {
    expect(namedBy('HUB-2 and HUB-1', 'HUB-3 and HUB-1', 'feature/hub-1-x'))->toBe(['HUB-1', 'HUB-2', 'HUB-3']);
});

test('a title or a body fixes an id that comes straight after Fixes, Closes or Resolves', function (string $text, array $fixed) {
    expect(fixedBy(title: $text))->toBe($fixed)
        ->and(fixedBy(body: $text))->toBe($fixed);
})->with([
    'Fixes' => ['Fixes HUB-5', ['HUB-5']],
    'closes, with a colon' => ['closes: HUB-5', ['HUB-5']],
    'RESOLVES, in a sentence' => ['This RESOLVES HUB-5.', ['HUB-5']],
    'in brackets' => ['Stop the leak (fixes HUB-5)', ['HUB-5']],
    'two spaces' => ['Fixes  HUB-5', ['HUB-5']],
    'a word for each' => ['Fixes HUB-5, closes HUB-6', ['HUB-5', 'HUB-6']],
    'the same one twice' => ['Fixes HUB-5. Closes HUB-5.', ['HUB-5']],
    'one word for two' => ['Fixes HUB-5 and HUB-6', ['HUB-5']],
    'one word for a list' => ['Fixes HUB-5, HUB-6', ['HUB-5']],
    'a negative, which is not understood' => ['It never closes HUB-5', ['HUB-5']],
    'just the id' => ['HUB-5', []],
    'another form of the word' => ["doesn't fix HUB-5, fixed HUB-5, closing HUB-5", []],
    'the end of a longer word' => ['prefixes HUB-5, auto-closes HUB-5, bug/fixes HUB-5, émfixes HUB-5', []],
    'words between' => ['Fixes the leak in HUB-5', []],
    'another sentence' => ['what it fixes. HUB-5 is next', []],
    'no space' => ['Fixes:HUB-5', []],
    'a space before the colon' => ['Fixes : HUB-5', []],
    'an id in lower case' => ['Fixes hub-5', []],
    'an id that would not link' => ['Fixes HUB-5.txt, fixes P-HUB-5, fixes HUB-05, fixes feature/HUB-5', []],
    'an address' => ['Fixes https://hub.example.com/issues/HUB-5', []],
]);

test("a body's Markdown decides whether it fixes an id", function (string $body, array $fixed) {
    expect(fixedBy(body: $body))->toBe($fixed);
})->with([
    'emphasis around both' => ['**Resolves HUB-5**', ['HUB-5']],
    'a list' => ["- Fixes HUB-5\n- Closes HUB-6", ['HUB-5', 'HUB-6']],
    "a link's text" => ['[Fixes HUB-5](https://example.com)', ['HUB-5']],
    'an entity for the space' => ['Fixes&nbsp;HUB-5', ['HUB-5']],
    'emphasis around the id' => ['Fixes **HUB-5**', []],
    'emphasis around the word' => ['**Fixes** HUB-5', []],
    'a link on the id' => ['Fixes [HUB-5](https://example.com)', []],
    'a line break between them' => ["Fixes\nHUB-5", []],
    'inline code' => ['`Fixes HUB-5`', []],
    'only the id in code' => ['Fixes `HUB-5`', []],
    'a fenced block' => ["```\nFixes HUB-5\n```", []],
    'an HTML block' => ['<div>Fixes HUB-5</div>', []],
    'an HTML comment' => ["<!--\n\nFixes HUB-5\n\n-->", []],
]);

test('a branch fixes nothing', function () {
    expect(fixedBy(branch: 'feature/hub-5-fixes-HUB-5'))->toBe([]);
});

test('a body over the limit is not read, while its branch and title are', function () {
    $atTheLimit = str_pad('HUB-1 ', RenderMarkdown::MAX_BYTES, 'a ');

    expect(namedBy(body: $atTheLimit))->toBe(['HUB-1'])
        ->and(namedBy('HUB-2', "{$atTheLimit}a", 'feature/hub-3'))->toBe(['HUB-3', 'HUB-2']);
});

// In a process of its own, with the memory a web request or a worker has by default.
test('a hostile body is read in the memory and time a worker has', function (string $unit, string $start = '') {
    $body = substr($start.str_repeat($unit, intdiv(RenderMarkdown::MAX_BYTES, strlen($unit)) + 1), 0, RenderMarkdown::MAX_BYTES);

    $result = Process::timeout(20)->input($body)->run([PHP_BINARY, '-d', 'memory_limit=128M', base_path('tests/Fixtures/find-named-issues.php')]);

    expect($result->successful())->toBeTrue($result->errorOutput().$result->output());
})->with([
    'nested quotes' => ['>'],
    'nested lists' => ['- '],
    'nested quotes and lists' => ['> - '],
    'open brackets' => ['['],
    'links inside links' => ['[a](b'],
    'images' => ['!['],
    'asterisks that could each open or close' => ['a**b*'],
    'asterisks and underscores' => ['*_'],
    'backticks' => ['`a``'],
    'table cells' => ["|a|\n|-|\n"],
    'autolinks' => ['www.a.co '],
    'ids' => ['HUB-1 '],
    'Fixes' => ['fixes '],
    'Fixes, then spaces' => [' ', 'x fixes'],
    'Fixes, each with spaces after it' => ['fixes'.str_repeat(' ', 500)],
    'Fixes with ids' => ['fixes HUB-1 '],
]);

// The worker's own limit is for the whole job. Searching back from each id, or over the same spaces again, would show here.
test('hostile text is searched in linear time', function (string $text) {
    $started = hrtime(true);
    // With no `-` ahead, the search would stop before it began.
    fixedBy(title: "{$text}-");

    expect((hrtime(true) - $started) / 1e9)->toBeLessThan(0.5);
})->with([
    'Fixes' => [fn () => str_repeat('fixes ', 8_000)],
    'spaces after Fixes' => [fn () => 'fixes'.str_repeat(' ', 50_000)],
    'spaces after each Fixes' => [fn () => str_repeat('fixes'.str_repeat(' ', 1_000), 50)],
    'ids' => [fn () => str_repeat('HUB-1 ', 8_000)],
    'an id that never ends' => [fn () => 'fixes HUB-'.str_repeat('1', 50_000).'x'],
]);

test('ids are looked up by key and number, in any project, and one with no issue is left out', function () {
    $hub = Project::factory()->create(['key' => 'HUB']);
    $demo = Project::factory()->create(['key' => 'DEMO']);
    $first = Issue::factory()->inProject($hub)->create(['title' => 'Renamed since the branch was made']);
    $other = Issue::factory()->inProject($demo)->create();

    $found = app(FindNamedIssues::class)->handle('Fixes DEMO-1, fixes HUB-9 and NONE-1', null, 'feature/hub-1-the-old-title');
    $ids = fn (array $issues): array => array_map(fn (Issue $issue): int => $issue->id, $issues);

    // In whatever order the database gives them.
    expect($ids($found['named']))->toEqual(['HUB-1' => $first->id, 'DEMO-1' => $other->id])
        ->and($ids($found['fixed']))->toBe(['DEMO-1' => $other->id]);
});

test('thousands of ids are looked up in two queries', function () {
    $project = Project::factory()->create(['key' => 'HUB']);
    Issue::factory()->inProject($project)->count(2)->create();
    $body = implode(' ', array_map(fn (int $number): string => "HUB-{$number}", range(1, 5_000)));

    DB::enableQueryLog();
    $found = app(FindNamedIssues::class)->handle('', $body, 'main');

    expect(array_keys($found['named']))->toEqualCanonicalizing(['HUB-1', 'HUB-2'])
        ->and(DB::getQueryLog())->toHaveCount(2);
});

test('a pull request that names nothing asks the database nothing', function () {
    DB::enableQueryLog();

    expect(app(FindNamedIssues::class)->handle('Fix the kettle', 'No issue.', 'fix-kettle'))->toBe(['named' => [], 'fixed' => []])
        ->and(DB::getQueryLog())->toBe([]);
});

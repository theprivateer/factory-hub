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
    return app(FindNamedIssues::class)->identifiers($title, $body, $branch);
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

test('a body over the limit is not read, while its branch and title are', function () {
    $atTheLimit = str_pad('HUB-1 ', RenderMarkdown::MAX_BYTES, 'a ');

    expect(namedBy(body: $atTheLimit))->toBe(['HUB-1'])
        ->and(namedBy('HUB-2', "{$atTheLimit}a", 'feature/hub-3'))->toBe(['HUB-3', 'HUB-2']);
});

// In a process of its own, with the memory a web request or a worker has by default.
test('a hostile body is read in the memory and time a worker has', function (string $unit) {
    $body = substr(str_repeat($unit, intdiv(RenderMarkdown::MAX_BYTES, strlen($unit)) + 1), 0, RenderMarkdown::MAX_BYTES);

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
]);

test('ids are looked up by key and number, in any project, and one with no issue is left out', function () {
    $hub = Project::factory()->create(['key' => 'HUB']);
    $demo = Project::factory()->create(['key' => 'DEMO']);
    $first = Issue::factory()->inProject($hub)->create(['title' => 'Renamed since the branch was made']);
    $other = Issue::factory()->inProject($demo)->create();

    $found = app(FindNamedIssues::class)->handle('DEMO-1, HUB-9 and NONE-1', null, 'feature/hub-1-the-old-title');

    expect(array_map(fn (Issue $issue): int => $issue->id, $found))->toBe(['HUB-1' => $first->id, 'DEMO-1' => $other->id]);
});

test('thousands of ids are looked up in two queries', function () {
    $project = Project::factory()->create(['key' => 'HUB']);
    Issue::factory()->inProject($project)->count(2)->create();
    $body = implode(' ', array_map(fn (int $number): string => "HUB-{$number}", range(1, 5_000)));

    DB::enableQueryLog();
    $found = app(FindNamedIssues::class)->handle('', $body, 'main');

    expect(array_keys($found))->toEqualCanonicalizing(['HUB-1', 'HUB-2'])
        ->and(DB::getQueryLog())->toHaveCount(2);
});

test('a pull request that names nothing asks the database nothing', function () {
    DB::enableQueryLog();

    expect(app(FindNamedIssues::class)->handle('Fix the kettle', 'No issue.', 'fix-kettle'))->toBe([])
        ->and(DB::getQueryLog())->toBe([]);
});

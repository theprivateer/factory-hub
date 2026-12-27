<?php

use App\Actions\Issues\FindIssues;
use App\Models\Issue;
use App\Models\Project;

beforeEach(function () {
    $this->hub = Project::factory()->create(['key' => 'HUB']);
});

/**
 * @return list<string>
 */
function foundTitles(string $search, ?Issue $except = null, int $limit = 10): array
{
    return app(FindIssues::class)->handle($search, $except, $limit)->pluck('title')->all();
}

test('an exact identifier comes first, in any case, then titles containing the text, newest first', function () {
    Issue::factory()->inProject($this->hub)->create(['title' => 'First', 'created_at' => now()->subDays(3)]);
    Issue::factory()->inProject($this->hub)->create(['title' => 'Older, about hub-1', 'created_at' => now()->subDays(2)]);
    Issue::factory()->inProject($this->hub)->create(['title' => 'Newer, about HUB-1', 'created_at' => now()->subDay()]);

    expect(foundTitles(' Hub-1 '))->toBe(['First', 'Newer, about HUB-1', 'Older, about hub-1']);
});

test('part of a title matches in any case', function () {
    Issue::factory()->inProject($this->hub)->create(['title' => 'Mend the Garden gate']);
    Issue::factory()->inProject($this->hub)->create(['title' => 'Paint the shed']);

    expect(foundTitles('garden G'))->toBe(['Mend the Garden gate']);
});

// A backslash is searched for as any one character, since it escapes in Postgres's LIKE and not in SQLite's. So a
// forward slash matches too, which shows here that the backslash was replaced.
test('a backslash in the search matches any one character', function (string $search, array $titles) {
    Issue::factory()->inProject($this->hub)->create(['title' => 'Rename App\Models in C:\\', 'created_at' => now()->subDay()]);
    Issue::factory()->inProject($this->hub)->create(['title' => 'Rename App/Models']);
    Issue::factory()->inProject($this->hub)->create(['title' => 'Paint the shed']);

    expect(foundTitles($search))->toBe($titles);
})->with([
    ['App\Models', ['Rename App/Models', 'Rename App\Models in C:\\']],
    ['C:\\', ['Rename App\Models in C:\\']],
]);

test('the excepted issue is left out and the limit holds, the exact one included', function () {
    $first = Issue::factory()->inProject($this->hub)->create(['title' => 'First']);
    Issue::factory()->count(3)->inProject($this->hub)->create(['title' => 'About HUB-1']);

    expect(foundTitles('HUB-1', except: $first))->toBe(['About HUB-1', 'About HUB-1', 'About HUB-1'])
        ->and(foundTitles('HUB-1', limit: 2))->toBe(['First', 'About HUB-1']);
});

test('blank text finds nothing', function (string $search) {
    Issue::factory()->inProject($this->hub)->create();

    expect(foundTitles($search))->toBe([]);
})->with(['', '   ', "\0"]);

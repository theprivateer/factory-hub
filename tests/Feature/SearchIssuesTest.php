<?php

use App\Actions\Issues\SearchIssues;
use App\Enums\IssueStatus;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\Project;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->hub = Project::factory()->create(['name' => 'Hub', 'key' => 'HUB']);
    $this->shed = Project::factory()->create(['name' => 'Shed', 'key' => 'SHED']);
});

/**
 * An issue with just these words, so that no made-up text can match by chance.
 *
 * @param  array<string, mixed>  $attributes
 */
function searchable(Project $project, string $title = 'Untitled', ?string $description = null, array $attributes = []): Issue
{
    return Issue::factory()->inProject($project)->create(['title' => $title, 'description' => $description, ...$attributes]);
}

function commented(Issue $issue, string $body): Comment
{
    return Comment::factory()->for($issue)->create(['body' => $body]);
}

/**
 * The ids of the issues a search finds, in order.
 *
 * @param  list<IssueStatus>  $statuses
 * @return list<string>
 */
function found(string $text, ?Project $project = null, array $statuses = []): array
{
    return app(SearchIssues::class)->handle($text, $project, $statuses)->getCollection()
        ->map(fn (Issue $issue): string => $issue->identifier())->all();
}

test('a word in a title, a description or a comment finds the issue, in any project', function () {
    searchable($this->hub, 'The kettle leaks');
    searchable($this->shed, description: 'A giraffe got in.');
    commented(searchable($this->hub), 'Try the trampoline.');

    expect(found('kettle'))->toBe(['HUB-1'])
        ->and(found('giraffe'))->toBe(['SHED-1'])
        ->and(found('trampoline'))->toBe(['HUB-2'])
        ->and(found('submarine'))->toBe([]);
});

test('an issue that matches in several places is listed once', function () {
    $issue = searchable($this->hub, 'Kettle', 'The kettle.');
    commented($issue, 'A kettle.');
    commented($issue, 'Another kettle.');

    $results = app(SearchIssues::class)->handle('kettle');

    expect($results->total())->toBe(1)->and($results->items())->toHaveCount(1);
});

test('the words are matched as words', function (string $text, bool $finds) {
    searchable($this->hub, 'Widgets are running', 'The quick brown fox. See app/Models/Issue.php and the issue_links table. Run it with --count.');

    expect(found($text))->toBe($finds ? ['HUB-1'] : []);
})->with([
    'an English ending' => ['widget', true],
    'another ending' => ['run', true],
    'the start of a word' => ['widg', false],
    'every word' => ['widgets fox', true],
    'not every word' => ['widgets giraffe', false],
    'a phrase' => ['"quick brown fox"', true],
    'words in another order as a phrase' => ['"brown quick"', false],
    'either word' => ['giraffe or fox', true],
    'a file name' => ['Issue.php', true],
    'a path' => ['app/Models', true],
    'a name with an underscore' => ['issue_links', true],
    'a flag' => ['--count', true],
    'a hyphen before a word excludes nothing' => ['widgets -fox', true],
    'nor does it after a space, with the word missing' => ['widgets -giraffe', false],
    'nor after a bracket' => ['widgets (-fox)', true],
    'nor after an exclamation mark' => ['widgets !-fox', true],
    'nor straight after a phrase' => ['"widgets"-fox', true],
    'nor before a phrase' => ['widgets -"fox"', true],
    'nor before a number' => ['widgets -7', false],
]);

test('a number after a dash is found as it was typed', function (string $title, string $text) {
    searchable($this->hub, $title);

    expect(found($text))->toBe(['HUB-1']);
})->with([
    'a signal' => ['kill -9 leaves the lock', 'kill -9'],
    'a signal in a phrase' => ['kill -9 leaves the lock', '"kill -9"'],
    'a phrase left open' => ['kill -9 leaves the lock', '"kill -9'],
    'a stray quote after it' => ['kill -9 leaves the lock', 'kill -9"'],
    'the number alone' => ['kill -9 leaves the lock', '-9'],
    'a return value' => ['The sum returns -1', 'returns -1'],
    'a decimal' => ['Offset -1.5 drifts', 'offset -1.5'],
    'letters after it' => ['Code -9abc fails', '-9abc'],
    'two dashes' => ['Passing --9 fails', '--9'],
    'a range' => ['Range -9-10 is off', '-9-10'],
    'in brackets' => ['Shift (-9) breaks', '(-9)'],
]);

test('words in angle brackets are found', function (string $text) {
    $mention = 'Use <flux:button> here and Collection<Widget> there.';
    searchable($this->hub, $mention, attributes: ['created_at' => now()]);
    searchable($this->hub, description: $mention, attributes: ['created_at' => now()->subDay()]);
    commented(searchable($this->hub, attributes: ['created_at' => now()->subDays(2)]), $mention);

    expect(found($text))->toBe(['HUB-1', 'HUB-2', 'HUB-3']);
})->with(['button', 'flux', 'widget', '<flux:button>', '"Collection<Widget>"']);

test('the words have to be in the title and description together, or in one comment', function () {
    $issue = searchable($this->hub, 'Kettle', 'Giraffe.');
    commented($issue, 'Trampoline.');
    commented($issue, 'Submarine.');

    expect(found('kettle giraffe'))->toBe(['HUB-1'])
        ->and(found('kettle trampoline'))->toBe([])
        ->and(found('trampoline submarine'))->toBe([]);
});

test('a title comes before a description with many mentions, which comes before comments', function (string $words) {
    $inComments = searchable($this->hub);
    commented($inComments, str_repeat("The {$words} again. ", 30));
    searchable($this->hub, description: str_repeat("The {$words} again. ", 30));
    searchable($this->hub, ucfirst($words));
    searchable($this->hub, description: "One {$words}.", attributes: ['created_at' => now()->subYear()]);

    expect(found($words))->toBe(['HUB-3', 'HUB-2', 'HUB-4', 'HUB-1']);
})->with(['kettle', 'kettle leaks', 'issue_links']);

test('issues that tie are newest first, and pages neither repeat nor skip them', function () {
    searchable($this->hub, 'Kettle', attributes: ['created_at' => now()->subDay()]);
    foreach (range(1, 4) as $ignored) {
        searchable($this->hub, 'Kettle', attributes: ['created_at' => now()->startOfDay()]);
    }
    searchable($this->hub, 'Kettle', attributes: ['created_at' => now()->addDay()]);

    $pages = collect(range(1, 3))->flatMap(function (int $page) {
        Paginator::currentPageResolver(fn (): int => $page);

        return app(SearchIssues::class)->handle('kettle', perPage: 2)->getCollection()->map->identifier();
    });

    expect($pages->all())->toBe(['HUB-6', 'HUB-5', 'HUB-4', 'HUB-3', 'HUB-2', 'HUB-1']);
});

test('results can be filtered by project and status, and finished issues are included', function () {
    foreach ([$this->hub, $this->shed] as $project) {
        searchable($project, 'Kettle', attributes: ['status' => IssueStatus::Todo, 'created_at' => now()->subDays(3)]);
        searchable($project, 'Kettle', attributes: ['status' => IssueStatus::Done, 'created_at' => now()->subDays(2)]);
        searchable($project, 'Kettle', attributes: ['status' => IssueStatus::Canceled, 'created_at' => now()->subDay()]);
    }

    expect(found('kettle'))->toHaveCount(6)
        ->and(found('kettle', $this->shed))->toBe(['SHED-3', 'SHED-2', 'SHED-1'])
        ->and(found('kettle', statuses: [IssueStatus::Done, IssueStatus::Todo]))->toBe(['SHED-2', 'HUB-2', 'SHED-1', 'HUB-1'])
        ->and(found('kettle', $this->hub, [IssueStatus::Canceled]))->toBe(['HUB-3']);
});

test('any text can be searched for without an error', function (string $text) {
    searchable($this->hub, 'Kettle', 'The description.');

    expect(found($text))->toBe([]);
})->with([
    'nothing' => [''],
    'spaces' => ['   '],
    'null bytes' => ["\0\0"],
    'invalid UTF-8' => ["\xFF\xFE\xC3"],
    'only common words' => ['the'],
    'only symbols' => ['!!!'],
    'query syntax' => ["a & | ! ( ) :* < > ' \\"],
    'a quote left open' => ['"'],
    'a hyphen' => ['-'],
    'a number after a hyphen' => ['-9'],
    'an empty phrase before one' => ['""-9'],
    'a quote after a hyphen' => ['-"'],
    'angle brackets' => ['<> < >'],
    'or alone' => ['or'],
    'a long word' => [str_repeat('a', 10_000)],
    'a long word of four-byte letters' => [str_repeat('𠀀', 10_000)],
]);

test('null bytes and invalid bytes are dropped from around a word', function () {
    searchable($this->hub, 'Kettle');

    expect(found("ket\0tle"))->toBe(['HUB-1'])
        ->and(found("kettle \xFF"))->toBe(['HUB-1']);
});

test('a text is cut to its first 200 characters', function () {
    expect(app(SearchIssues::class)->clean('  '.str_repeat('é', 300)))->toBe(str_repeat('é', 200));
});

test('the whole of an id finds its issue', function (string $text) {
    $ctln = Project::factory()->create(['key' => 'CTLN']);
    $issue = searchable($ctln, attributes: ['number' => 162]);

    expect(app(SearchIssues::class)->exact($text)?->is($issue))->toBeTrue();
})->with(['CTLN-162', 'ctln-162', '  Ctln-162  ', "\u{00A0}CTLN-162\n"]);

test('anything else is not an id', function (string $text) {
    $ctln = Project::factory()->create(['key' => 'CTLN']);
    searchable($ctln, attributes: ['number' => 162]);

    expect(app(SearchIssues::class)->exact($text))->toBeNull();
})->with([
    'an unknown number' => ['CTLN-163'],
    'an unknown project' => ['NOPE-162'],
    'a number too big for the column' => ['CTLN-99999999999999999999'],
    'an id inside a longer text' => ['see CTLN-162'],
    'an id with more after it' => ['CTLN-162 again'],
    'a long text starting with one' => ['CTLN-162'.str_repeat(' ', 300).'again'],
    'invalid UTF-8' => ["CTLN-162\xFF"],
    'nothing' => [''],
]);

test('a changed title or description is found by its new words only', function () {
    $issue = searchable($this->hub, 'Kettle', 'Giraffe.');

    $issue->forceFill(['title' => 'Trampoline', 'description' => 'Submarine.'])->save();

    expect(found('kettle'))->toBe([])
        ->and(found('giraffe'))->toBe([])
        ->and(found('trampoline'))->toBe(['HUB-1'])
        ->and(found('submarine'))->toBe(['HUB-1']);
});

test('a deleted comment is not found', function () {
    $comment = commented(searchable($this->hub), 'Kettle.');

    $comment->delete();

    expect(found('kettle'))->toBe([]);
});

test('the words are left out of what a model shows', function () {
    $issue = searchable($this->hub, 'Kettle');
    $comment = commented($issue, 'Kettle.');

    expect($issue->fresh()->toArray())->not->toHaveKey('search')
        ->and($comment->fresh()->toArray())->not->toHaveKey('search');
});

/**
 * The worst case there is for the size of the words: every character a four-byte letter, in hyphenated pairs, which
 * Postgres keeps both whole and in parts. Uncut, this would be far past the 1 MB at which to_tsvector fails.
 */
test('a very long text of the biggest words can still be saved, and its start is found', function () {
    // 49,400 different letters, more than the text before the cut holds, from two blocks of Chinese ones.
    $letter = function (int $number): string {
        $number %= 49_400;

        return mb_chr($number < 42_000 ? 0x20000 + $number : 0x2CEB0 + $number - 42_000);
    };
    $text = '';

    // The second letter moves on each time they come round, so that no pair is met twice.
    for ($pair = 0; $pair < 75_000; $pair++) {
        $text .= $letter(2 * $pair).'-'.$letter(2 * $pair + 1 + intdiv($pair, 24_700)).' ';
    }

    $text = 'kettle '.$text.' giraffe';
    expect(mb_strlen($text))->toBeGreaterThan(300_000);

    $issue = searchable($this->hub, mb_substr(str_replace('kettle ', '', $text), 0, 255), $text);
    commented(searchable($this->shed), $text);

    expect(found('kettle'))->toBe(['HUB-1', 'SHED-1'])
        ->and(found($letter(0).'-'.$letter(1)))->toBe(['HUB-1', 'SHED-1'])
        ->and(found('giraffe'))->toBe([])
        // Every pair and letter before the cut is a word of its own, so this really is the size it's meant to be.
        ->and((int) DB::table('issues')->where('id', $issue->id)->value(DB::raw('length(search)')))->toBeGreaterThan(70_000);
});

test('a word too long to be indexed is skipped, and saving works', function () {
    $text = str_repeat('a', 5_000).' kettle';

    searchable($this->hub, description: $text);
    commented(searchable($this->shed), $text);

    expect(found('kettle'))->toBe(['HUB-1', 'SHED-1']);
});

test('the migration can be undone, and done again for rows that are there', function () {
    searchable($this->hub, 'Kettle');
    commented(searchable($this->shed), 'Kettle.');
    $migration = require database_path('migrations/2026_12_28_070000_add_search_to_issues_and_comments_tables.php');

    $migration->down();

    expect(Schema::hasColumn('issues', 'search'))->toBeFalse()
        ->and(Schema::hasColumn('comments', 'search'))->toBeFalse();

    $migration->up();

    expect(found('kettle'))->toBe(['HUB-1', 'SHED-1']);
});

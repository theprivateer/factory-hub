<?php

/**
 * Renders a full page of comments in a process of its own: the longest that are formatted, all of the densest text, of
 * different words or of issue ids, or short ones that are all ids. It renders the comments alone, or with `page` the
 * whole issue page, as a request for it. RenderMarkdownTest runs it with a memory limit, and gives it the name of its
 * own test database. It refuses any other kind of database, works in a transaction and rolls it back.
 */

use App\Enums\IssueStatus;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = $argv[1] ?? '';
TestCase::ensureTestDatabase('pgsql', $database);

config([
    'database.default' => 'comments',
    'database.connections' => ['comments' => [...config('database.connections.pgsql'), 'database' => $database, 'url' => null]],
    'cache.default' => 'array',
    'session.driver' => 'array',
    'queue.default' => 'sync',
]);
DB::purge();

if (DB::connection()->getDriverName() !== 'pgsql' || DB::connection()->getDatabaseName() !== $database) {
    fwrite(STDERR, 'Not the test database, so nothing was run.');
    exit(1);
}

DB::beginTransaction();

$issue = Issue::factory()->create();
$author = User::factory()->create();
$kind = $argv[2] ?? '';
$wholePage = ($argv[3] ?? '') === 'page';
$ofIds = in_array($kind, ['ids', 'short-ids'], true);

// The densest text to format has no words. Words, all different, are what make `search` big, which is read with each
// comment.
$body = str_repeat('[', 50 * 1024);

if ($kind === 'words') {
    $words = array_map(fn (int $word): string => strtr(substr(md5((string) $word), 0, 8), '0123456789', 'ghijklmnop'), range(1, 6_000));
    $body = substr(implode(' ', $words), 0, 50 * 1024);
}

// Nothing but ids of issues that exist, more of them than one text links, whose titles are as long as they get and all
// characters that have to be escaped. They're closed, so each link has its class too. Short comments are all formatted.
if ($ofIds) {
    $hub = Project::factory()->create(['key' => 'HUB']);
    Issue::factory()->count(510)->inProject($hub)->by($author)->withStatus(IssueStatus::Duplicate)
        ->create(['title' => str_repeat('"', 255), 'description' => null, 'reporter_id' => $author->id]);
    $ids = implode(' ', array_map(fn (int $id): string => "HUB-{$id}", range(1, 510)));
    $body = $kind === 'ids' ? substr(str_repeat($ids.' ', 20), 0, 50 * 1024) : $ids;
}

for ($number = 0; $number < 50; $number++) {
    Comment::factory()->for($issue)->by($author)->create(['body' => $body]);
}

auth()->login($author);

if ($wholePage) {
    $issue->forceFill(['description' => $body])->save();
    $response = $app->make(HttpKernel::class)->handle(Request::create(route('issues.show', $issue->identifier())));
    $html = (string) $response->getContent();
} else {
    $html = Livewire::mount('issue-comments', ['issue' => $issue]);
}

$peak = memory_get_peak_usage(true);

DB::rollBack();

if ($wholePage && $response->getStatusCode() !== 200) {
    fwrite(STDERR, 'The page answered '.$response->getStatusCode());
    exit(1);
}

$asWritten = substr_count($html, 'class="as-written"');
echo (substr_count($html, 'class="markdown"') - $asWritten).' formatted, '.$asWritten.' as written';

if ($ofIds) {
    echo ', '.substr_count($html, 'class="closed-issue"').' issue links';
}

// For anyone measuring: the test reads only what's printed above.
fwrite(STDERR, 'Peak '.round($peak / 1024 / 1024, 1).' MB, '.intdiv(strlen($html), 1024).' KB of HTML');

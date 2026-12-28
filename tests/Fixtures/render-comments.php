<?php

/**
 * Renders a full page of the longest comments that are formatted, all of the densest text or of different words, in a
 * process of its own. RenderMarkdownTest runs it with a memory limit, and gives it the name of its own test database.
 * It refuses any other kind of database, works in a transaction and rolls it back.
 */

use App\Models\Comment;
use App\Models\Issue;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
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

// The densest text to format has no words. Words, all different, are what make `search` big, which is read with each
// comment.
$body = str_repeat('[', 50 * 1024);

if (($argv[2] ?? '') === 'words') {
    $words = array_map(fn (int $word): string => strtr(substr(md5((string) $word), 0, 8), '0123456789', 'ghijklmnop'), range(1, 6_000));
    $body = substr(implode(' ', $words), 0, 50 * 1024);
}

for ($number = 0; $number < 50; $number++) {
    Comment::factory()->for($issue)->by($author)->create(['body' => $body]);
}

auth()->login($author);
$html = Livewire::mount('issue-comments', ['issue' => $issue]);

DB::rollBack();

$asWritten = substr_count($html, 'class="as-written"');
echo (substr_count($html, 'class="markdown"') - $asWritten).' formatted, '.$asWritten.' as written';

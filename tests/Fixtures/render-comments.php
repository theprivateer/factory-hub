<?php

/**
 * Renders a full page of the longest comments that are formatted, all of the densest text, in a process of its own.
 * RenderMarkdownTest runs it with a memory limit. It uses a new database in memory, whatever the environment says.
 */

use App\Models\Comment;
use App\Models\Issue;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config([
    'database.default' => 'comments',
    'database.connections' => ['comments' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]],
    'cache.default' => 'array',
    'session.driver' => 'array',
    'queue.default' => 'sync',
]);
DB::purge();

if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
    fwrite(STDERR, 'Not the database in memory, so nothing was run.');
    exit(1);
}

Artisan::call('migrate', ['--force' => true]);

$issue = Issue::factory()->create();
$author = User::factory()->create();

for ($number = 0; $number < 50; $number++) {
    Comment::factory()->for($issue)->by($author)->create(['body' => str_repeat('[', 50 * 1024)]);
}

auth()->login($author);
$html = Livewire::mount('issue-comments', ['issue' => $issue]);

$asWritten = substr_count($html, 'class="as-written"');
echo (substr_count($html, 'class="markdown"') - $asWritten).' formatted, '.$asWritten.' as written';

<?php

/**
 * Finds the ids named by a pull request body given on standard input, in a process of its own. FindNamedIssuesTest runs
 * it with a memory limit. It asks the database nothing.
 */

use App\Actions\GitHub\FindNamedIssues;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

echo json_encode(array_map(count(...), $app->make(FindNamedIssues::class)->identifiers('', stream_get_contents(STDIN), 'main')));

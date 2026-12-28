<?php

/**
 * Renders the Markdown given on standard input, in a process of its own. RenderMarkdownTest runs it with a memory limit.
 * With `--any-length`, text too long to be formatted goes to the parser all the same, to test the parser's own limits.
 * With `--times=N`, it's rendered N times, as a page of texts would be, and the last is given.
 */

use App\Actions\Issues\FindMentionedIssues;
use App\Actions\Markdown\RenderMarkdown;
use App\Actions\Markdown\SplitCollapsibleSections;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$renderMarkdown = in_array('--any-length', $argv, true)
    ? new RenderMarkdown($app->make(SplitCollapsibleSections::class), $app->make(FindMentionedIssues::class), PHP_INT_MAX)
    : $app->make(RenderMarkdown::class);

$markdown = stream_get_contents(STDIN);
$times = (int) (getopt('', ['times:', 'any-length'])['times'] ?? 1);

for ($time = 1; $time < $times; $time++) {
    $renderMarkdown->handle($markdown);
}

echo $renderMarkdown->handle($markdown)->toHtml();

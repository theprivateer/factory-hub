<?php

/**
 * Renders the Markdown given on standard input, in a process of its own. RenderMarkdownTest runs it with a memory limit.
 * With `--any-length`, text too long to be formatted goes to the parser all the same, to test the parser's own limits.
 */

use App\Actions\Markdown\RenderMarkdown;
use App\Actions\Markdown\SplitCollapsibleSections;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$renderMarkdown = in_array('--any-length', $argv, true)
    ? new RenderMarkdown($app->make(SplitCollapsibleSections::class), PHP_INT_MAX)
    : $app->make(RenderMarkdown::class);

echo $renderMarkdown->handle(stream_get_contents(STDIN))->toHtml();

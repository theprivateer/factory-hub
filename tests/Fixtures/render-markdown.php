<?php

/**
 * Renders the Markdown given on standard input, in a process of its own. RenderMarkdownTest runs it with a memory limit.
 */

use App\Actions\Markdown\RenderMarkdown;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

echo $app->make(RenderMarkdown::class)->handle(stream_get_contents(STDIN))->toHtml();

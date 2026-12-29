<?php

namespace App\Console\Commands\Concerns;

use App\Models\Upload;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints how a finished upload goes into Markdown.
 *
 * @mixin Command
 */
trait PrintsUploadMarkdown
{
    private function printMarkdown(Upload $upload): void
    {
        $this->line('Use it in Markdown as:');
        // Raw, or the console would take <...> in the file's name for formatting.
        $this->output->writeln($upload->markdown(), OutputInterface::OUTPUT_RAW);
    }
}

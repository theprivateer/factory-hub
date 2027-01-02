<?php

namespace App\Console\Commands\Concerns;

use App\Actions\Uploads\CopyUploads;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * What the copy of uploaded files and its restore print: a line for each problem, then the counts.
 */
trait PrintsCopiedUploads
{
    /**
     * @param  array{copied: int, present: int, problems: array<string, string>, stoppedEarly: bool}  $result
     */
    private function printCopied(array $result): void
    {
        foreach ($result['problems'] as $path => $problem) {
            $this->line(OutputFormatter::escape("{$path}: {$problem}"));
        }

        if ($result['stoppedEarly']) {
            $this->components->error($this->stoppedEarly());
        }

        $this->line($this->counts($result));
    }

    /**
     * @param  array{copied: int, present: int, problems: array<string, string>, stoppedEarly: bool}  $result
     */
    private function counts(array $result): string
    {
        return "Copied: {$result['copied']}. Already there: {$result['present']}. Problems: ".count($result['problems']).'.';
    }

    private function stoppedEarly(): string
    {
        return 'Stopped early after '.CopyUploads::MAX_ERRORS_IN_A_ROW.' storage errors in a row, so not every upload was tried.';
    }
}

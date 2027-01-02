<?php

namespace App\Console\Commands;

use App\Actions\Linear\ImportFromLinear;
use App\Actions\Linear\LinearApi;
use App\Actions\Linear\LinearReadFailed;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Brings Linear's teams, labels, projects and issues into Hub (docs/linear-import.md), and prints what it made, changed and
 * skipped. It prints names, and issues' identifiers, but never an issue's title, a reporter's name or address, a summary, a
 * description, an id, the key or Linear's own messages, and logs nothing.
 *
 * In production it asks first, and has no --force, so it never runs there unattended.
 */
#[Signature('linear:import')]
#[Description("Bring Hub's projects, labels, initiatives and issues in line with Linear's teams, labels, projects and issues")]
class ImportFromLinearCommand extends Command
{
    use ConfirmableTrait;

    public function handle(LinearApi $linear, ImportFromLinear $import): int
    {
        try {
            $linear->ensureKey();

            // First, so that the wrong database is noticed.
            $this->printLine("Bringing Linear's teams, labels, projects and issues into the database ".DB::connection()->getDatabaseName().'.');

            if (! $this->confirmToProceed("Names, colours, summaries, descriptions, statuses and groups edited in Hub will be replaced by Linear's, and so will everything about an issue from Linear that was edited in Hub.")) {
                return self::FAILURE;
            }

            $report = $import->handle();
        } catch (LinearReadFailed $failure) {
            $this->components->error($failure->getMessage());
            $this->line('Nothing was saved.');

            return self::FAILURE;
        }

        $this->printLine($report->read());
        $this->newLine();

        if ($report->problems() !== []) {
            $this->components->error("Nothing was saved, as Hub can't take it all:");

            foreach ($report->problems() as $problem) {
                $this->printLine("  {$problem}");
            }

            $this->newLine();
            $this->line('Put these right, then run it again.');

            return self::FAILURE;
        }

        foreach ($report->lines() as $line) {
            $this->printLine($line);
        }

        $this->newLine();
        $this->line($report->changedNothing() ? 'Nothing changed: Hub already matches Linear.' : 'Done.');

        return self::SUCCESS;
    }

    /**
     * Print text that has names in it as it is: one line, with nothing a terminal would act on. That leaves out control
     * characters, line separators and what turns the text after it around, which could make a line read as another.
     */
    private function printLine(string $text): void
    {
        // Scrubbed first, as a pattern with `u` gives null for text that isn't valid UTF-8.
        $this->line(OutputFormatter::escape((string) preg_replace('/[\p{Cc}\x{2028}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', mb_scrub($text, 'UTF-8'))));
    }
}

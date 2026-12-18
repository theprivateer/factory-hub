<?php

namespace App\Console\Commands;

use App\Models\Issue;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use JsonException;

/**
 * Checks Hub's branch names (Issue::branchNameFor()) against a Linear export, before the migration relies on them. It
 * reads only the file it's given and never calls Linear.
 *
 * The export is private and this repo is public, so it never prints the export's content, at any verbosity: only how
 * many entries matched, differed and were skipped, and errors that are fixed sentences. It fails when any differ, so a
 * mismatch shows in the exit code too, and when none were compared, so a file in the wrong shape can't pass. An entry is skipped when it isn't an object, lacks a string id, title or
 * gitBranchName, or its id isn't a key and a number, such as HUB-5.
 */
#[Signature('linear:check-branch-names {path : A Linear export: JSON with an "issues" list, or a list, of issues with id, title and gitBranchName}')]
#[Description("Check Hub's branch names against a Linear export, printing only counts")]
class CheckLinearBranchNamesCommand extends Command
{
    public function handle(): int
    {
        $path = (string) $this->argument('path');

        if (! File::isFile($path)) {
            $this->components->error("There's no file at {$path}.");

            return self::FAILURE;
        }

        try {
            $data = json_decode(File::get($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->components->error("{$path} isn't JSON.");

            return self::FAILURE;
        }

        $issues = $this->issuesIn($data);

        if ($issues === null) {
            $this->components->error("{$path} has no list of issues.");

            return self::FAILURE;
        }

        $matched = 0;
        $differed = 0;
        $skipped = 0;

        foreach ($issues as $entry) {
            $parts = $this->partsOf($entry);

            if ($parts === null) {
                $skipped++;

                continue;
            }

            [$key, $number, $title, $branchName] = $parts;

            if (Issue::branchNameFor($key, $number, $title) === $branchName) {
                $matched++;
            } else {
                $differed++;
            }
        }

        $this->line("Matched: {$matched}. Differed: {$differed}. Skipped: {$skipped}.");

        if ($matched + $differed === 0) {
            $this->components->error("{$path} has no issues to compare.");

            return self::FAILURE;
        }

        return $differed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The list of issues: the file itself when it's a list, or its "issues" when that is.
     *
     * @return list<mixed>|null
     */
    private function issuesIn(mixed $data): ?array
    {
        if (! is_array($data)) {
            return null;
        }

        if (array_is_list($data)) {
            return $data;
        }

        $issues = $data['issues'] ?? null;

        return is_array($issues) && array_is_list($issues) ? $issues : null;
    }

    /**
     * An entry's key, number, title and branch name, or null when it should be skipped.
     *
     * @return array{string, int, string, string}|null
     */
    private function partsOf(mixed $entry): ?array
    {
        if (! is_array($entry) || array_is_list($entry)) {
            return null;
        }

        $id = $entry['id'] ?? null;
        $title = $entry['title'] ?? null;
        $branchName = $entry['gitBranchName'] ?? null;

        if (! is_string($id) || ! is_string($title) || ! is_string($branchName)) {
            return null;
        }

        if (preg_match('/^([A-Za-z0-9]+)-([0-9]+)$/', $id, $matches) !== 1) {
            return null;
        }

        return [$matches[1], (int) $matches[2], $title, $branchName];
    }
}

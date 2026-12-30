<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Models\Issue;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Replaces an exact piece of an issue's description, which has to appear exactly once, so the change lands where it was
 * meant to. It's kept as a version, as a whole rewrite is, through ChangeIssueDescription.
 *
 * It takes no version number: it always applies to the current text, read with the issue row locked, so it keeps
 * whatever others have written since the caller read the description.
 */
class PatchIssueDescription
{
    public function __construct(private ChangeIssueDescription $changeIssueDescription) {}

    /**
     * @throws ValidationException
     */
    public function handle(Actor $actor, Issue $issue, string $old, string $new): Issue
    {
        $old = Issue::normaliseLineEndings($old);
        $new = Issue::normaliseLineEndings($new);

        DB::transaction(function () use ($actor, $issue, $old, $new): void {
            $locked = Issue::query()->whereKey($issue->getKey())->lockForUpdate()->firstOrFail();
            $description = $this->replace(Issue::normaliseLineEndings($locked->description ?? ''), $old, $new);

            // The number is read under the lock, which is held until this transaction ends, so it can't be out of date.
            $this->changeIssueDescription->handle($actor, $locked, $locked->currentDescriptionVersion(), $description);
        }, attempts: 3);

        return $issue->refresh();
    }

    /**
     * @throws ValidationException
     */
    private function replace(string $description, string $old, string $new): string
    {
        if ($old === '') {
            throw ValidationException::withMessages(['description' => "Give the text to replace: it can't be empty."]);
        }

        return substr_replace($description, $new, $this->positionOf($description, $old), strlen($old));
    }

    /**
     * Where a text that isn't empty starts in a description, in bytes. It has to be there exactly once.
     *
     * @param  string  $called  what the messages call the text
     *
     * @throws ValidationException with `description`
     */
    public function positionOf(string $description, string $text, string $called = 'The text to replace'): int
    {
        $count = $this->countMatches($description, $text);

        if ($count === 0) {
            throw ValidationException::withMessages([
                'description' => "{$called} isn't in the description. It has to match exactly, spaces and line breaks included.",
            ]);
        }

        if ($count > 1) {
            throw ValidationException::withMessages([
                'description' => "{$called} appears {$count} times in the description. Include more of the text around it, so it appears once.",
            ]);
        }

        return (int) strpos($description, $text);
    }

    /**
     * Counts every place the text starts, including places that overlap, such as "--" twice in "---", which
     * substr_count() would count once. Searching by bytes is safe: in UTF-8 a whole character or more can't match
     * from the middle of another.
     */
    private function countMatches(string $description, string $old): int
    {
        $count = 0;

        for ($at = strpos($description, $old); $at !== false; $at = strpos($description, $old, $at + 1)) {
            $count++;
        }

        return $count;
    }
}

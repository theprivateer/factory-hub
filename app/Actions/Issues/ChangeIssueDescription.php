<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Models\Issue;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The one way to change an issue's description: it takes the whole new text and keeps it as the next version, with
 * whoever wrote it (a person or a program). Text that comes to the same after Issue::normaliseDescription() changes
 * nothing.
 *
 * `$version` is the number of the version the new text was made from, so an edit of an out-of-date copy can't undo
 * someone else's. It's refused, with a message on `version`, unless it's still the current one, even when the text is
 * the same as the current text. Take it, with the text, from `$issue->latestDescriptionVersion` when the description
 * is opened, and send it back with the edit. Never look it up when saving, or read it separately after the text: either
 * could pair old text with a new number. An issue with no versions is at version 0.
 */
class ChangeIssueDescription
{
    /**
     * @throws ValidationException
     */
    public function handle(Actor $actor, Issue $issue, int $version, ?string $description): Issue
    {
        $description = Issue::normaliseDescription($description);

        DB::transaction(function () use ($actor, $issue, $version, $description): void {
            $locked = Issue::query()->whereKey($issue->getKey())->lockForUpdate()->firstOrFail();
            $current = $locked->currentDescriptionVersion();

            if ($version < $current) {
                throw ValidationException::withMessages(['version' => 'The description has changed since you opened it.']);
            }

            if ($version > $current) {
                throw ValidationException::withMessages([
                    'version' => "The description has no version {$version}: it's at version {$current}.",
                ]);
            }

            if (Issue::normaliseDescription($locked->description) === $description) {
                return;
            }

            $locked->recordDescription($description, $actor);
        }, attempts: 3);

        return $issue->refresh();
    }
}

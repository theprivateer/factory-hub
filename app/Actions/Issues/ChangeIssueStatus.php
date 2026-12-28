<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Enums\IssueStatus;
use App\Models\Issue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moves an issue to a status, keeping the change with whoever made it (a person or a program). Moving it to the status
 * it's already in changes nothing.
 *
 * It can't move an issue to Duplicate, which needs the issue it's a duplicate of: LinkIssues is the way in. Moving an
 * issue out of Duplicate removes its "duplicate of" link, which both issues keep as a change.
 */
class ChangeIssueStatus
{
    /**
     * @throws ValidationException
     */
    public function handle(Actor $actor, Issue $issue, IssueStatus $status): Issue
    {
        DB::transaction(function () use ($actor, $issue, $status): void {
            // The original is touched when this moves the issue out of Duplicate, so the two are locked together.
            $locked = Issue::lockTogether([$issue->id, Issue::originalIdOf($issue->id)])->get($issue->id)
                ?? throw (new ModelNotFoundException)->setModel(Issue::class, [$issue->id]);

            if ($locked->status === $status) {
                return;
            }

            if ($status === IssueStatus::Duplicate) {
                throw ValidationException::withMessages(['status' => "Say which issue it's a duplicate of."]);
            }

            if ($locked->status === IssueStatus::Duplicate) {
                $locked->removeOriginalLink($actor);
            }

            $locked->recordStatus($status, $actor);
        }, attempts: 3);

        return $issue->refresh();
    }
}

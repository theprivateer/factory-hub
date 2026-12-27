<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Enums\IssueLinkType;
use App\Enums\IssueStatus;
use App\Models\Issue;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moves an issue to a status, keeping the change with whoever made it (a person or a program). Moving it to the status
 * it's already in changes nothing.
 *
 * It can't move an issue to Duplicate, which needs the issue it's a duplicate of: LinkIssues is the way in. Moving an
 * issue out of Duplicate removes its "duplicate of" link.
 */
class ChangeIssueStatus
{
    /**
     * @throws ValidationException
     */
    public function handle(Actor $actor, Issue $issue, IssueStatus $status): Issue
    {
        DB::transaction(function () use ($actor, $issue, $status): void {
            $locked = Issue::query()->whereKey($issue->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === $status) {
                return;
            }

            if ($status === IssueStatus::Duplicate) {
                throw ValidationException::withMessages(['status' => "Say which issue it's a duplicate of."]);
            }

            if ($locked->status === IssueStatus::Duplicate) {
                $this->removeOriginal($locked);
            }

            $locked->recordStatus($status, $actor);
        }, attempts: 3);

        return $issue->refresh();
    }

    /**
     * Remove the link to the issue this one was a duplicate of, touching that issue.
     */
    private function removeOriginal(Issue $duplicate): void
    {
        $link = $duplicate->outgoingLinks()->where('type', IssueLinkType::DuplicateOf)->first();

        if ($link === null) {
            return;
        }

        $link->delete();
        $link->relatedIssue->touch();
    }
}

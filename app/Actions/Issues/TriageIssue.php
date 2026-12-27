<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Enums\IssueStatus;
use App\Models\Issue;
use Illuminate\Validation\ValidationException;

/**
 * Moves an issue out of Triage, to Backlog, Todo, Canceled or Duplicate, with MoveIssue. Only an issue that's still in
 * Triage is moved, so someone acting on an out-of-date list can't drag back an issue that another has since moved.
 */
class TriageIssue
{
    /**
     * The statuses an issue can be triaged to.
     */
    public const array STATUSES = [IssueStatus::Backlog, IssueStatus::Todo, IssueStatus::Canceled, IssueStatus::Duplicate];

    public function __construct(private MoveIssue $moveIssue) {}

    /**
     * The original is read only for Duplicate.
     *
     * @throws ValidationException with `status` when the issue can't be moved there or has already left Triage, and
     *                             `link` when it can't be a duplicate of the original
     */
    public function handle(Actor $actor, Issue $issue, IssueStatus $status, ?Issue $original = null): Issue
    {
        if (! in_array($status, self::STATUSES, true)) {
            throw ValidationException::withMessages(['status' => 'Triage can move an issue only to Backlog, Todo, Canceled or Duplicate.']);
        }

        return $this->moveIssue->handle($actor, $issue, IssueStatus::Triage, $status, $original);
    }
}

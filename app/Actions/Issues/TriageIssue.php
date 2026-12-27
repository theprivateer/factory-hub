<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Enums\IssueLinkType;
use App\Enums\IssueStatus;
use App\Models\Issue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moves an issue out of Triage, to Backlog, Todo, Canceled or Duplicate, keeping the change with whoever made it (a
 * person or a program). Duplicate needs the original, and links the two with LinkIssues; the others use
 * ChangeIssueStatus.
 *
 * Only an issue that's still in Triage is moved, so someone acting on an out-of-date list can't drag back an issue that
 * another has since moved. It's checked with the issue's row locked, in the transaction that moves it.
 */
class TriageIssue
{
    /**
     * The statuses an issue can be triaged to.
     */
    public const array STATUSES = [IssueStatus::Backlog, IssueStatus::Todo, IssueStatus::Canceled, IssueStatus::Duplicate];

    public function __construct(private ChangeIssueStatus $changeIssueStatus, private LinkIssues $linkIssues) {}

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

        $original = $status === IssueStatus::Duplicate ? $original : null;

        if ($status === IssueStatus::Duplicate && $original === null) {
            throw ValidationException::withMessages(['status' => "Say which issue it's a duplicate of."]);
        }

        DB::transaction(function () use ($actor, $issue, $status, $original): void {
            // Both rows at once, in LinkIssues' order, so two opposite duplicates can't deadlock.
            $locked = Issue::query()
                ->whereKey(array_filter([$issue->id, $original?->id]))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $current = $locked->get($issue->id) ?? throw (new ModelNotFoundException)->setModel(Issue::class, [$issue->id]);

            if ($current->status !== IssueStatus::Triage) {
                throw ValidationException::withMessages([
                    'status' => "{$current->identifier()} is already in {$current->status->label()}, so it wasn't moved.",
                ]);
            }

            if ($original !== null) {
                $this->linkIssues->handle($actor, $current, IssueLinkType::DuplicateOf, $original);
            } else {
                $this->changeIssueStatus->handle($actor, $current, $status);
            }
        }, attempts: 3);

        return $issue->refresh();
    }
}

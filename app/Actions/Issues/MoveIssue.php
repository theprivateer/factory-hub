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
 * Moves an issue from the status someone was shown to any other, keeping the change with whoever made it (a person or a
 * program). Duplicate needs the original, and links the two with LinkIssues; the others use ChangeIssueStatus.
 *
 * Only an issue that's still in the first status is moved, so someone acting on an out-of-date page can't undo a move
 * another has since made. It's checked with the issue's row locked, in the transaction that moves it.
 */
class MoveIssue
{
    public function __construct(private ChangeIssueStatus $changeIssueStatus, private LinkIssues $linkIssues) {}

    /**
     * The original is read only for Duplicate. Moving to the same status changes nothing.
     *
     * @throws ValidationException with `status` when the issue has left the first status or there's no original for
     *                             Duplicate, and `link` when it can't be a duplicate of the original
     */
    public function handle(Actor $actor, Issue $issue, IssueStatus $from, IssueStatus $to, ?Issue $original = null): Issue
    {
        $original = $to === IssueStatus::Duplicate && $from !== $to ? $original : null;

        if ($to === IssueStatus::Duplicate && $from !== $to && $original === null) {
            throw ValidationException::withMessages(['status' => "Say which issue it's a duplicate of."]);
        }

        DB::transaction(function () use ($actor, $issue, $from, $to, $original): void {
            // Both rows at once, in LinkIssues' order, so two opposite duplicates can't deadlock.
            $locked = Issue::query()
                ->whereKey(array_filter([$issue->id, $original?->id]))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $current = $locked->get($issue->id) ?? throw (new ModelNotFoundException)->setModel(Issue::class, [$issue->id]);

            if ($current->status !== $from) {
                throw ValidationException::withMessages([
                    'status' => "{$current->identifier()} is already in {$current->status->label()}, so it wasn't moved.",
                ]);
            }

            if ($original !== null) {
                $this->linkIssues->handle($actor, $current, IssueLinkType::DuplicateOf, $original);
            } else {
                $this->changeIssueStatus->handle($actor, $current, $to);
            }
        }, attempts: 3);

        return $issue->refresh();
    }
}

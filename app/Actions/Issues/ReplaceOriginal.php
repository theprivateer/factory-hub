<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Enums\IssueLinkType;
use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\IssueLink;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Makes an issue that was shown in Duplicate a duplicate of another original, with LinkIssues, keeping the change with
 * whoever made it (a person or a program).
 *
 * LinkIssues alone would move the issue back to Duplicate if someone had just moved it out. Here only one that's still in
 * Duplicate is changed, as MoveIssue does for a move: it's checked with the issue's row locked, in the same transaction.
 */
class ReplaceOriginal
{
    public function __construct(private LinkIssues $linkIssues) {}

    /**
     * The link, whose `wasRecentlyCreated` is false when it was already the original.
     *
     * @throws ValidationException with `status` when the issue has left Duplicate, and `link` when it can't be a
     *                             duplicate of the original
     */
    public function handle(Actor $actor, Issue $issue, Issue $original): IssueLink
    {
        $link = DB::transaction(function () use ($actor, $issue, $original): IssueLink {
            // Every row LinkIssues will need, so two changes to the same issues can't deadlock.
            $current = Issue::lockTogether([$issue->id, $original->id, Issue::originalIdOf($issue->id)])->get($issue->id)
                ?? throw (new ModelNotFoundException)->setModel(Issue::class, [$issue->id]);

            $current->ensureStillIn(IssueStatus::Duplicate);

            return $this->linkIssues->handle($actor, $current, IssueLinkType::DuplicateOf, $original);
        }, attempts: 3);

        $issue->refresh();

        return $link;
    }
}

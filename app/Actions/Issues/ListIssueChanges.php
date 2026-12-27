<?php

namespace App\Actions\Issues;

use App\Models\Issue;
use App\Models\IssueChange;
use App\Models\IssueStatusChange;
use Illuminate\Support\Collection;

/**
 * What has changed on an issue, newest first: its moves between statuses and the changes to its other fields together,
 * each with its actor. A new issue's first status is a move from nothing. Edits of the description aren't among them.
 *
 * It gives the newest LIMIT, and whether there are more. Changes in the same second are in the order they were made
 * among those of one kind, with the moves above the others.
 */
class ListIssueChanges
{
    public const int LIMIT = 100;

    /**
     * @return array{changes: Collection<int, IssueStatusChange|IssueChange>, hasMore: bool}
     */
    public function handle(Issue $issue): array
    {
        // One more of each than is shown says whether there are more.
        $moves = $issue->statusChanges()->with('actor')->reorder('id', 'desc')->limit(self::LIMIT + 1)->get();
        $others = $issue->fieldChanges()->with('actor')->reorder('id', 'desc')->limit(self::LIMIT + 1)->get();

        // Sorting keeps the order of those that tie.
        $changes = collect([...$moves, ...$others])
            ->sortByDesc(fn (IssueStatusChange|IssueChange $change): int => $change->created_at?->getTimestamp() ?? 0)
            ->values();

        return [
            'changes' => $changes->take(self::LIMIT),
            'hasMore' => $changes->count() > self::LIMIT,
        ];
    }
}

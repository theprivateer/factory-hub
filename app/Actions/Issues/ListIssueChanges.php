<?php

namespace App\Actions\Issues;

use App\Models\DescriptionVersion;
use App\Models\Issue;
use App\Models\IssueChange;
use App\Models\IssueStatusChange;
use Illuminate\Support\Collection;

/**
 * What has changed on an issue, newest first: its moves between statuses, the changes to its other fields and the edits
 * of its description together, each with its actor. A new issue's first status is a move from nothing. An edit is its
 * DescriptionVersion without the text; version 1 isn't listed, since it came with the issue.
 *
 * It gives the newest LIMIT, and whether there are more. Changes in the same second are in the order they were made
 * among those of one kind, with the moves first, then the fields, then the edits.
 */
class ListIssueChanges
{
    public const int LIMIT = 100;

    /**
     * @return array{changes: Collection<int, IssueStatusChange|IssueChange|DescriptionVersion>, hasMore: bool}
     */
    public function handle(Issue $issue): array
    {
        // One more of each than is shown says whether there are more.
        $moves = $issue->statusChanges()->with('actor')->reorder('id', 'desc')->limit(self::LIMIT + 1)->get();
        $others = $issue->fieldChanges()->with('actor')->reorder('id', 'desc')->limit(self::LIMIT + 1)->get();
        $edits = $issue->descriptionVersions()->withoutText()->with('actor')->where('version', '>', 1)
            ->reorder('version', 'desc')->limit(self::LIMIT + 1)->get();

        // Sorting keeps the order of those that tie.
        $changes = collect([...$moves, ...$others, ...$edits])
            ->sortByDesc(fn (IssueStatusChange|IssueChange|DescriptionVersion $change): int => $change->created_at?->getTimestamp() ?? 0)
            ->values();

        return [
            'changes' => $changes->take(self::LIMIT),
            'hasMore' => $changes->count() > self::LIMIT,
        ];
    }
}

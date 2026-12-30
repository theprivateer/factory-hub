<?php

namespace App\Actions\Initiatives;

use App\Models\DescriptionVersion;
use App\Models\Initiative;
use App\Models\InitiativeChange;
use Illuminate\Support\Collection;

/**
 * What has changed on an initiative, newest first: the changes to its name, summary and status and the edits of its
 * description together, each with its actor. An edit is its DescriptionVersion without the text; version 1 isn't listed,
 * since it came with the initiative.
 *
 * It gives the newest LIMIT, and whether there are more. Changes in the same second are in the order they were made among
 * those of one kind, with the fields first, then the edits.
 */
class ListInitiativeChanges
{
    public const int LIMIT = 100;

    /**
     * @return array{changes: Collection<int, InitiativeChange|DescriptionVersion>, hasMore: bool}
     */
    public function handle(Initiative $initiative): array
    {
        // One more of each than is shown says whether there are more.
        $fields = $initiative->fieldChanges()->with('actor')->reorder('id', 'desc')->limit(self::LIMIT + 1)->get();
        $edits = $initiative->descriptionVersions()->withoutText()->with('actor')->where('version', '>', 1)
            ->reorder('version', 'desc')->limit(self::LIMIT + 1)->get();

        // Sorting keeps the order of those that tie.
        $changes = collect([...$fields, ...$edits])
            ->sortByDesc(fn (InitiativeChange|DescriptionVersion $change): int => $change->created_at?->getTimestamp() ?? 0)
            ->values();

        return [
            'changes' => $changes->take(self::LIMIT),
            'hasMore' => $changes->count() > self::LIMIT,
        ];
    }
}

<?php

namespace App\Actions\Labels;

use App\Models\Label;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;

/**
 * Lists the labels to choose from for an issue: those that can still be added, and any it has already, even retired, so
 * they can be taken off.
 */
class ListLabelsToChoose
{
    /**
     * The labels by name in their groups, which are by name too, with those in none last.
     *
     * @param  array<int, int>  $chosenIds  the labels the issue has
     * @return BaseCollection<int, Collection<int, Label>>
     */
    public function handle(array $chosenIds): BaseCollection
    {
        return Label::query()
            ->where(fn (Builder $query) => $query->whereNull('retired_at')->orWhereKey($chosenIds))
            ->with('group')
            ->orderBy('name')
            ->get()
            ->groupBy(fn (Label $label): int => $label->label_group_id ?? 0)
            ->sortBy(fn (Collection $labels): array => [$labels->first()->group === null, $labels->first()->group?->name])
            ->toBase();
    }
}

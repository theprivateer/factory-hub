<?php

namespace App\Actions\Labels;

use App\Models\Label;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Refuses labels an issue can't take: a retired label that isn't already on it, or a second label from a pick-one
 * group. Labels are added, not swapped, so the caller removes the old one first. Labels already on the issue are
 * ignored when added again.
 *
 * Whatever attaches the labels should call this inside the same transaction, with the issue row locked.
 */
class EnsureLabelsCanBeAdded
{
    /**
     * @param  Collection<int, Label>  $current  the labels on the issue now
     * @param  Collection<int, Label>  $adding  the labels being added
     *
     * @throws ValidationException
     */
    public function handle(Collection $current, Collection $adding): void
    {
        $current->loadMissing('group');
        $adding->loadMissing('group');

        $currentIds = $current->modelKeys();

        /** @var Collection<int, Label> $new */
        $new = $adding->unique('id')->reject(fn (Label $label): bool => in_array($label->id, $currentIds, true));

        $messages = [];

        foreach ($new as $label) {
            if ($label->isRetired()) {
                $messages[] = "{$label->name} is retired and can't be added.";
            }
        }

        $afterAdding = $current->toBase()->merge($new)->values();

        $pickOneGroups = $afterAdding
            ->filter(fn (Label $label): bool => $label->group?->isPickOne() === true)
            ->groupBy('label_group_id');

        foreach ($pickOneGroups as $labels) {
            if ($labels->count() > 1) {
                $names = $labels->pluck('name')->all();
                $last = array_pop($names);
                $list = $names === [] ? $last : implode(', ', $names).' and '.$last;

                $messages[] = "An issue can have only one {$labels->first()->group->name} label: {$list}.";
            }
        }

        if ($messages !== []) {
            throw ValidationException::withMessages(['labels' => $messages]);
        }
    }
}

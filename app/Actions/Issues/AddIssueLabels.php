<?php

namespace App\Actions\Issues;

use App\Actions\Labels\EnsureLabelsCanBeAdded;
use App\Models\Issue;
use App\Models\Label;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds labels to an issue, keeping the ones it has. A label already on it is left as it is; a retired label or a
 * second label from a pick-one group is refused, so swapping a pick-one label is RemoveIssueLabels, then this.
 */
class AddIssueLabels
{
    public function __construct(private EnsureLabelsCanBeAdded $ensureLabelsCanBeAdded) {}

    /**
     * @param  Collection<int, Label>  $labels
     *
     * @throws ValidationException
     */
    public function handle(Issue $issue, Collection $labels): Issue
    {
        DB::transaction(function () use ($issue, $labels): void {
            $locked = Issue::query()->whereKey($issue->getKey())->lockForUpdate()->firstOrFail();
            $current = $locked->labels()->get();

            $this->ensureLabelsCanBeAdded->handle($current, $labels);

            $adding = array_values(array_diff(array_unique($labels->modelKeys()), $current->modelKeys()));

            if ($adding === []) {
                return;
            }

            $locked->labels()->attach($adding);
            $locked->touch();
        });

        return $issue->refresh();
    }
}

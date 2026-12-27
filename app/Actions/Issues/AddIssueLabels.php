<?php

namespace App\Actions\Issues;

use App\Actions\Labels\EnsureLabelsCanBeAdded;
use App\Contracts\Actor;
use App\Enums\IssueField;
use App\Models\Issue;
use App\Models\Label;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds labels to an issue, keeping the ones it has, and a change for each one added, with whoever added it (a person or
 * a program). A label already on it is left as it is; a retired label or a second label from a pick-one group is
 * refused, so swapping a pick-one label is ChooseIssueLabel.
 */
class AddIssueLabels
{
    public function __construct(private EnsureLabelsCanBeAdded $ensureLabelsCanBeAdded) {}

    /**
     * @param  Collection<int, Label>  $labels
     *
     * @throws ValidationException
     */
    public function handle(Actor $actor, Issue $issue, Collection $labels): Issue
    {
        DB::transaction(function () use ($actor, $issue, $labels): void {
            $locked = Issue::query()->whereKey($issue->getKey())->lockForUpdate()->firstOrFail();
            $current = $locked->labels()->get();

            $this->ensureLabelsCanBeAdded->handle($current, $labels);

            $adding = $labels->unique('id')->except($current->modelKeys());

            if ($adding->isEmpty()) {
                return;
            }

            $locked->labels()->attach($adding->modelKeys());
            $locked->touch();

            foreach ($adding as $label) {
                $locked->recordChange(IssueField::Label, null, $label->name, $actor);
            }
        });

        return $issue->refresh();
    }
}

<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Enums\IssueField;
use App\Models\Issue;
use App\Models\Label;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Takes labels off an issue, keeping a change for each one removed, with whoever removed it (a person or a program).
 * Labels it doesn't have are ignored.
 */
class RemoveIssueLabels
{
    /**
     * @param  Collection<int, Label>  $labels
     */
    public function handle(Actor $actor, Issue $issue, Collection $labels): Issue
    {
        DB::transaction(function () use ($actor, $issue, $labels): void {
            $locked = Issue::query()->whereKey($issue->getKey())->lockForUpdate()->firstOrFail();
            $removing = $locked->labels()->whereKey($labels->modelKeys())->get();

            if ($removing->isEmpty()) {
                return;
            }

            $locked->labels()->detach($removing->modelKeys());
            $locked->touch();

            foreach ($removing as $label) {
                $locked->recordChange(IssueField::Label, $label->name, null, $actor);
            }
        });

        return $issue->refresh();
    }
}

<?php

namespace App\Actions\Issues;

use App\Models\Issue;
use App\Models\Label;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Takes labels off an issue. Labels it doesn't have are ignored.
 */
class RemoveIssueLabels
{
    /**
     * @param  Collection<int, Label>  $labels
     */
    public function handle(Issue $issue, Collection $labels): Issue
    {
        DB::transaction(function () use ($issue, $labels): void {
            $locked = Issue::query()->whereKey($issue->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->labels()->detach($labels->modelKeys()) > 0) {
                $locked->touch();
            }
        });

        return $issue->refresh();
    }
}

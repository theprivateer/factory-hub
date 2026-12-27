<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Enums\IssueField;
use App\Enums\IssuePriority;
use App\Models\Issue;
use Illuminate\Support\Facades\DB;

/**
 * Sets an issue's priority, keeping the change with whoever made it (a person or a program). The same priority again
 * changes nothing.
 */
class ChangeIssuePriority
{
    public function handle(Actor $actor, Issue $issue, IssuePriority $priority): Issue
    {
        DB::transaction(function () use ($actor, $issue, $priority): void {
            $locked = Issue::query()->whereKey($issue->getKey())->lockForUpdate()->firstOrFail();
            $old = $locked->priority;

            if ($old === $priority) {
                return;
            }

            $locked->priority = $priority;
            $locked->save();
            $locked->recordChange(IssueField::Priority, $old->label(), $priority->label(), $actor);
        }, attempts: 3);

        return $issue->refresh();
    }
}

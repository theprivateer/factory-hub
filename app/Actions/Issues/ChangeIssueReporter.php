<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Enums\IssueField;
use App\Models\Issue;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Sets the person an issue came from, keeping the change with whoever made it (a person or a program). The same person
 * again changes nothing.
 */
class ChangeIssueReporter
{
    public function handle(Actor $actor, Issue $issue, User $reporter): Issue
    {
        DB::transaction(function () use ($actor, $issue, $reporter): void {
            $locked = Issue::query()->whereKey($issue->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->reporter_id === $reporter->id) {
                return;
            }

            $old = $locked->reporter->name;

            $locked->reporter_id = $reporter->id;
            $locked->save();
            $locked->recordChange(IssueField::Reporter, $old, $reporter->name, $actor);
        }, attempts: 3);

        return $issue->refresh();
    }
}

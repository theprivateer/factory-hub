<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Enums\IssueStatus;
use App\Models\Issue;
use Illuminate\Support\Facades\DB;

/**
 * Moves an issue to a status, keeping the change with whoever made it (a person or a program). Moving it to the status
 * it's already in changes nothing.
 */
class ChangeIssueStatus
{
    public function handle(Actor $actor, Issue $issue, IssueStatus $status): Issue
    {
        DB::transaction(function () use ($actor, $issue, $status): void {
            $locked = Issue::query()->whereKey($issue->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === $status) {
                return;
            }

            $locked->recordStatus($status, $actor);
        });

        return $issue->refresh();
    }
}

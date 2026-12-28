<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Enums\IssueField;
use App\Models\Issue;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sets the person an issue came from, keeping the change with whoever made it (a person or a program). The same person
 * again changes nothing. They're locked until it's saved, so they can't be removed meanwhile, and one who has been is
 * refused.
 */
class ChangeIssueReporter
{
    /**
     * @throws ValidationException with `reporter`
     */
    public function handle(Actor $actor, Issue $issue, User $reporter): Issue
    {
        DB::transaction(function () use ($actor, $issue, $reporter): void {
            $locked = Issue::query()->whereKey($issue->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->reporter_id === $reporter->id) {
                return;
            }

            $new = User::lockReporter($reporter);
            $old = $locked->reporter->name;

            $locked->reporter_id = $new->id;
            $locked->save();
            $locked->recordChange(IssueField::Reporter, $old, $new->name, $actor);
        }, attempts: 3);

        return $issue->refresh();
    }
}

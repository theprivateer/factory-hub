<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Enums\IssueField;
use App\Models\Initiative;
use App\Models\Issue;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Puts an issue in an initiative in its project, or, with null, in none, keeping the change with whoever made it (a
 * person or a program). The same initiative again changes nothing.
 */
class ChangeIssueInitiative
{
    /**
     * @throws ValidationException
     */
    public function handle(Actor $actor, Issue $issue, ?Initiative $initiative): Issue
    {
        DB::transaction(function () use ($actor, $issue, $initiative): void {
            $locked = Issue::query()->whereKey($issue->getKey())->lockForUpdate()->firstOrFail();

            if ($initiative !== null && $initiative->project_id !== $locked->project_id) {
                throw ValidationException::withMessages(['initiative' => "{$initiative->name} is in another project."]);
            }

            if ($locked->initiative_id === $initiative?->id) {
                return;
            }

            $old = $locked->initiative?->name;

            $locked->initiative_id = $initiative?->id;
            $locked->save();
            $locked->recordChange(IssueField::Initiative, $old, $initiative?->name, $actor);
        }, attempts: 3);

        return $issue->refresh();
    }
}

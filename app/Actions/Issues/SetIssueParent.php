<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Enums\IssueField;
use App\Models\Issue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Makes an issue a sub-issue of another, or, with null, a top-level issue again, keeping the change on the sub-issue with
 * whoever made it (a person or a program). The parent it already has changes nothing.
 *
 * The parent may be in another project, as Linear allows, but it can't be the issue itself or any issue under it, so an
 * issue is never its own ancestor.
 */
class SetIssueParent
{
    /**
     * @throws ValidationException
     */
    public function handle(Actor $actor, Issue $issue, ?Issue $parent): Issue
    {
        if ($parent?->is($issue)) {
            throw ValidationException::withMessages(['parent' => "An issue can't be its own parent."]);
        }

        DB::transaction(function () use ($actor, $issue, $parent): void {
            $locked = Issue::lockTogether([$issue->id, $parent?->id]);
            $child = $locked->get($issue->id) ?? throw (new ModelNotFoundException)->setModel(Issue::class, [$issue->id]);
            $new = $parent === null
                ? null
                : ($locked->get($parent->id) ?? throw (new ModelNotFoundException)->setModel(Issue::class, [$parent->id]));

            if ($child->parent_id === $new?->id) {
                return;
            }

            if ($new !== null) {
                $this->ensureNotUnder($child, $new);
            }

            $old = $child->parent;

            $child->parent_id = $new?->id;
            $child->save();
            $child->recordChange(IssueField::Parent, $old?->identifier(), $new?->identifier(), $actor);
        }, attempts: 3);

        return $issue->refresh();
    }

    /**
     * Refuse a parent that's under the issue, walking up from the parent, already locked, and locking each row on the way.
     * The locks stop two people putting each issue under the other at once. Issues already visited stop the walk, so bad
     * data can't loop forever.
     *
     * @throws ValidationException
     */
    private function ensureNotUnder(Issue $issue, Issue $parent): void
    {
        $visited = [];
        $current = $parent;

        while ($current !== null && ! in_array($current->id, $visited, true)) {
            if ($current->id === $issue->id) {
                throw ValidationException::withMessages([
                    'parent' => "{$parent->identifier()} is under {$issue->identifier()}, so it can't be its parent.",
                ]);
            }

            $visited[] = $current->id;
            $current = $current->parent_id === null
                ? null
                : Issue::query()->whereKey($current->parent_id)->lockForUpdate()->first();
        }
    }
}

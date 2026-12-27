<?php

namespace App\Actions\Issues;

use App\Models\Issue;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Makes an issue a sub-issue of another, or, with null, a top-level issue again. The parent may be in another project,
 * as Linear allows, but it can't be the issue itself or any issue under it, so an issue is never its own ancestor.
 */
class SetIssueParent
{
    /**
     * @throws ValidationException
     */
    public function handle(Issue $issue, ?Issue $parent): Issue
    {
        DB::transaction(function () use ($issue, $parent): void {
            $locked = Issue::query()->whereKey($issue->getKey())->lockForUpdate()->firstOrFail();

            if ($parent !== null) {
                $this->ensureNotUnder($locked, $parent);
            }

            $locked->parent_id = $parent?->id;

            if ($locked->isDirty('parent_id')) {
                $locked->save();
            }
        });

        return $issue->refresh();
    }

    /**
     * Refuse a parent that's the issue itself or under it, walking up from the parent with each row locked. Issues
     * already visited stop the walk, so bad data can't loop forever.
     *
     * @throws ValidationException
     */
    private function ensureNotUnder(Issue $issue, Issue $parent): void
    {
        if ($parent->is($issue)) {
            throw ValidationException::withMessages(['parent' => "An issue can't be its own parent."]);
        }

        $visited = [];
        $current = Issue::query()->whereKey($parent->getKey())->lockForUpdate()->first();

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

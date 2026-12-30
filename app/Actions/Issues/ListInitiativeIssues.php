<?php

namespace App\Actions\Issues;

use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Initiative;
use App\Models\Issue;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * An initiative's issues in every status, a page at a time, each with its project and only the columns a list shows. The
 * page number is the request's, as Laravel's paginator reads it.
 *
 * Unfinished ones come first, then Done, Canceled and Duplicate. In each, they're by priority, Urgent first and No priority
 * last, then the oldest first. The order ends with the id, so issues that tie keep their places between pages.
 */
class ListInitiativeIssues
{
    public const int PER_PAGE = 50;

    /**
     * @param  int|null  $page  null for the request's
     * @return LengthAwarePaginator<int, Issue>
     */
    public function handle(Initiative $initiative, int $perPage = self::PER_PAGE, ?int $page = null): LengthAwarePaginator
    {
        return Issue::query()
            // Only what a list shows, so no description is read.
            ->select(['id', 'project_id', 'number', 'title', 'status'])
            ->where('initiative_id', $initiative->id)
            ->with('project')
            ->orderByRaw('case status when ? then 1 when ? then 2 when ? then 3 else 0 end', [
                IssueStatus::Done->value,
                IssueStatus::Canceled->value,
                IssueStatus::Duplicate->value,
            ])
            // None is stored as 0, below Urgent's 1, so it's put last first.
            ->orderByRaw('case when priority = ? then 1 else 0 end', [IssuePriority::None->value])
            ->orderBy('priority')
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate($perPage, page: $page);
    }
}

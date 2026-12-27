<?php

namespace App\Actions\Issues;

use App\Enums\IssuePriority;
use App\Enums\IssueSort;
use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * One project's issues, a page at a time, each with its project, reporter, initiative and labels (by name). The page
 * number is the request's, as Laravel's paginator reads it.
 *
 * With no statuses asked for, it lists every one that isn't closed; otherwise exactly those asked for. By priority,
 * Urgent comes first and No priority last, then the oldest first. Every order ends with the id, so issues that tie
 * keep their places between pages.
 */
class ListProjectIssues
{
    public const int PER_PAGE = 50;

    /**
     * @param  list<IssueStatus>  $statuses
     * @return LengthAwarePaginator<int, Issue>
     */
    public function handle(
        Project $project,
        array $statuses = [],
        IssueSort $sort = IssueSort::Priority,
        int $perPage = self::PER_PAGE,
    ): LengthAwarePaginator {
        if ($statuses === []) {
            $statuses = array_values(array_filter(IssueStatus::cases(), fn (IssueStatus $status): bool => ! $status->isClosed()));
        }

        $query = Issue::query()
            ->where('project_id', $project->id)
            ->whereIn('status', $statuses)
            ->with([
                'project',
                'reporter',
                'initiative',
                'labels' => fn ($query) => $query->orderBy('name'),
            ]);

        $this->order($query, $sort);

        return $query->paginate($perPage);
    }

    /**
     * @param  Builder<Issue>  $query
     */
    private function order(Builder $query, IssueSort $sort): void
    {
        match ($sort) {
            // None is stored as 0, below Urgent's 1, so it's put last first.
            IssueSort::Priority => $query
                ->orderByRaw('case when priority = ? then 1 else 0 end', [IssuePriority::None->value])
                ->orderBy('priority')
                ->orderBy('created_at')
                ->orderBy('id'),
            IssueSort::Newest => $query->orderByDesc('created_at')->orderByDesc('id'),
            IssueSort::Updated => $query->orderByDesc('updated_at')->orderByDesc('id'),
        };
    }
}

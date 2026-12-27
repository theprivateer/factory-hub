<?php

namespace App\Actions\Issues;

use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The issues in Triage, newest first, in one project or across them all, a page at a time. Each comes with its project,
 * reporter and labels (by name). The page number is the request's, as Laravel's paginator reads it.
 */
class ListTriageIssues
{
    public const int PER_PAGE = 50;

    /**
     * @return LengthAwarePaginator<int, Issue>
     */
    public function handle(?Project $project = null, int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        return Issue::query()
            ->where('status', IssueStatus::Triage)
            ->when($project !== null, fn (Builder $query) => $query->where('project_id', $project?->id))
            ->with([
                'project',
                'reporter',
                'labels' => fn ($query) => $query->orderBy('name'),
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}

<?php

namespace App\Actions\Initiatives;

use App\Enums\InitiativeStatus;
use App\Models\Initiative;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The initiatives in one project or across them all, a page at a time, each with its project, the counts its progress()
 * needs and only the columns a list shows. The page number is the request's, as Laravel's paginator reads it.
 *
 * With no statuses asked for, it lists every one that isn't closed; otherwise exactly those asked for. They're in order of
 * their project's name, then status, then name. Every order ends with the id, so ones that tie keep their places between
 * pages.
 */
class ListInitiatives
{
    public const int PER_PAGE = 50;

    /**
     * What's being worked on comes first, and what's over last.
     */
    private const array STATUS_ORDER = [
        InitiativeStatus::InProgress,
        InitiativeStatus::Planned,
        InitiativeStatus::Backlog,
        InitiativeStatus::Completed,
        InitiativeStatus::Canceled,
    ];

    /**
     * @param  list<InitiativeStatus>  $statuses
     * @param  int|null  $page  null for the request's
     * @return LengthAwarePaginator<int, Initiative>
     */
    public function handle(array $statuses = [], ?Project $project = null, int $perPage = self::PER_PAGE, ?int $page = null): LengthAwarePaginator
    {
        if ($statuses === []) {
            $statuses = array_values(array_filter(InitiativeStatus::cases(), fn (InitiativeStatus $status): bool => ! $status->isClosed()));
        }

        $query = Initiative::query()
            // Only what a list shows, so no description is read.
            ->select(['initiatives.id', 'initiatives.project_id', 'initiatives.name', 'initiatives.summary', 'initiatives.status', 'initiatives.updated_at'])
            ->join('projects', 'projects.id', '=', 'initiatives.project_id')
            ->whereIn('initiatives.status', $statuses)
            ->when($project !== null, fn (Builder $query) => $query->where('initiatives.project_id', $project?->id))
            ->withCount(Initiative::progressCounts())
            ->with('project')
            ->orderBy('projects.name')
            ->orderBy('projects.id');

        foreach (self::STATUS_ORDER as $status) {
            $query->orderByRaw('case when initiatives.status = ? then 0 else 1 end', [$status->value]);
        }

        return $query->orderBy('initiatives.name')->orderBy('initiatives.id')->paginate($perPage, page: $page);
    }
}

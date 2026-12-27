<?php

namespace App\Actions\Projects;

use App\Enums\IssueStatus;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Every project by name, each with `triage_count`, how many of its issues are in Triage. The sidebar shows them, and
 * their sum beside Triage. It's one query however many projects there are.
 */
class ListProjectsWithTriageCounts
{
    /**
     * @return Collection<int, Project>
     */
    public function handle(): Collection
    {
        return Project::query()
            ->withCount(['issues as triage_count' => fn (Builder $query) => $query->where('status', IssueStatus::Triage)])
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }
}

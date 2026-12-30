<?php

namespace App\Mcp\Tools;

use App\Actions\Projects\ListProjectsWithTriageCounts;
use App\Enums\IssueStatus;
use App\Models\Project;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_projects')]
#[Description('The projects with their keys, and the statuses every project uses, each with its type.')]
#[IsReadOnly]
class ListProjects extends HubTool
{
    protected function answer(Request $request): ResponseFactory
    {
        $projects = app(ListProjectsWithTriageCounts::class)->handle();

        $summary = $projects->isEmpty()
            ? 'No projects.'
            : $this->counted($projects->count(), 'project').': '.$projects->pluck('key')->join(', ').'.';

        return $this->reply($summary, [
            'statuses' => array_map(
                fn (IssueStatus $status): array => ['name' => $status->label(), 'type' => $status->type()->value],
                IssueStatus::cases(),
            ),
            'projects' => $projects->map(fn (Project $project): array => [
                'key' => $project->key,
                'name' => $project->name,
                'url' => route('projects.show', $project->key),
            ])->values()->all(),
        ]);
    }
}

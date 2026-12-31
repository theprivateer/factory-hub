<?php

namespace App\Mcp\Tools;

use App\Actions\Projects\ListProjectsWithTriageCounts;
use App\Http\Resources\ProjectListResource;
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

        return $this->reply($summary, (new ProjectListResource($projects))->resolve());
    }
}

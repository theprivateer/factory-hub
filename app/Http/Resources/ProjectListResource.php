<?php

namespace App\Http\Resources;

use App\Enums\IssueStatus;
use App\Models\Project;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The projects, and the statuses every one of them uses.
 *
 * @property-read Collection<int, Project> $resource
 */
class ProjectListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'statuses' => array_map(
                fn (IssueStatus $status): array => ['name' => $status->label(), 'type' => $status->type()->value],
                IssueStatus::cases(),
            ),
            'projects' => $this->resource->map(fn (Project $project): array => [
                'key' => $project->key,
                'name' => $project->name,
                'url' => route('projects.show', $project->key),
            ])->values()->all(),
        ];
    }
}

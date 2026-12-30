<?php

namespace App\Http\Resources;

use App\Enums\IssueLinkType;
use App\Models\Issue;
use App\Models\Label;
use App\Models\Upload;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An issue in full. It reads project, reporter, actor, initiative, labels.group, parent.project, children.project, both
 * ends of the links with their projects, and comments_count, so load those first.
 *
 * @property-read Issue $resource
 */
class IssueResource extends JsonResource
{
    /**
     * @param  array<string, Upload>  $uploads  the finished uploads the description names, by id
     */
    public function __construct(Issue $issue, private array $uploads)
    {
        parent::__construct($issue);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $issue = $this->resource;
        $worker = $issue->lastMovedToInProgressBy();
        $initiative = $issue->initiative;
        $links = [];

        foreach (IssueLinkType::cases() as $type) {
            $links[$type->value] = $issue->issuesLinkedAs($type)->map($this->summary(...))->values()->all();
        }

        return [
            'id' => $issue->identifier(),
            'url' => route('issues.show', $issue->identifier()),
            'project' => ['key' => $issue->project->key, 'name' => $issue->project->name],
            'title' => $issue->title,
            'description' => $issue->description,
            'status' => $issue->status->label(),
            'status_type' => $issue->status->type()->value,
            'priority' => $issue->priority->label(),
            'reporter' => ['name' => $issue->reporter->name],
            'created_by' => (new ActorResource($issue->actor))->resolve(),
            'last_worked_on_by' => $worker === null ? null : (new ActorResource($worker))->resolve(),
            'labels' => $issue->labels->map(fn (Label $label): array => ['name' => $label->name, 'group' => $label->group?->name])->values()->all(),
            'initiative' => $initiative === null ? null : [
                'id' => $initiative->id,
                'name' => $initiative->name,
                'status' => $initiative->status->label(),
                'url' => route('initiatives.show', $initiative->id),
            ],
            'parent' => $issue->parent === null ? null : $this->summary($issue->parent),
            'sub_issues' => $issue->children->map($this->summary(...))->values()->all(),
            'links' => $links,
            // Null, not [], until Hub keeps them: an empty list would say there are none.
            'pull_requests' => null,
            'files' => FileResource::listFor($issue->description, $this->uploads),
            'branch' => $issue->branchName(),
            'comment_count' => (int) $issue->getAttribute('comments_count'),
            'created_at' => $issue->created_at?->toIso8601ZuluString(),
            'updated_at' => $issue->updated_at?->toIso8601ZuluString(),
            'started_at' => $issue->started_at?->toIso8601ZuluString(),
            'completed_at' => $issue->completed_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Issue $issue): array
    {
        return (new IssueSummaryResource($issue))->resolve();
    }
}

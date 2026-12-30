<?php

namespace App\Http\Resources;

use App\Enums\IssueLinkType;
use App\Models\Issue;
use App\Models\Label;
use App\Models\Upload;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An issue in full. It reads project, reporter, actor, latestDescriptionVersion, initiative, labels.group,
 * parent.project, children.project, both ends of the links with their projects, and comments_count, so load those first.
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

        return [
            'id' => $issue->identifier(),
            'url' => route('issues.show', $issue->identifier()),
            'project' => ['key' => $issue->project->key, 'name' => $issue->project->name],
            'title' => $issue->title,
            'description' => $issue->latestDescription(),
            'description_version' => $issue->latestDescriptionVersion->version ?? 0,
            'status' => $issue->status->label(),
            'status_type' => $issue->status->type()->value,
            'priority' => $issue->priority->label(),
            'reporter' => ['name' => $issue->reporter->name],
            'created_by' => (new ActorResource($issue->actor))->resolve(),
            'last_worked_on_by' => $worker === null ? null : (new ActorResource($worker))->resolve(),
            'labels' => self::labelsOf($issue),
            'initiative' => self::initiativeOf($issue),
            'parent' => $issue->parent === null ? null : (new IssueSummaryResource($issue->parent))->resolve(),
            'sub_issues' => IssueSummaryResource::collection($issue->children)->resolve(),
            'links' => self::linksOf($issue),
            // Null, not [], until Hub keeps them: an empty list would say there are none.
            'pull_requests' => null,
            'files' => FileResource::listFor($issue->latestDescription(), $this->uploads),
            'branch' => $issue->branchName(),
            'comment_count' => (int) $issue->getAttribute('comments_count'),
            'created_at' => $issue->created_at?->toIso8601ZuluString(),
            'updated_at' => $issue->updated_at?->toIso8601ZuluString(),
            'started_at' => $issue->started_at?->toIso8601ZuluString(),
            'completed_at' => $issue->completed_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * An issue's labels as replies give them. It reads labels.group.
     *
     * @return array<int, array{name: string, group: string|null}>
     */
    public static function labelsOf(Issue $issue): array
    {
        return $issue->labels->map(fn (Label $label): array => ['name' => $label->name, 'group' => $label->group?->name])->values()->all();
    }

    /**
     * An issue's links as replies give them, by kind, each named from this issue's end. It reads both ends of the links
     * with their projects.
     *
     * @return array<string, array<mixed>>
     */
    public static function linksOf(Issue $issue): array
    {
        $links = [];

        foreach (IssueLinkType::cases() as $type) {
            $links[$type->value] = IssueSummaryResource::collection($issue->issuesLinkedAs($type))->resolve();
        }

        return $links;
    }

    /**
     * The initiative an issue is in, as replies give it.
     *
     * @return array{id: int, name: string, status: string, url: string}|null
     */
    public static function initiativeOf(Issue $issue): ?array
    {
        $initiative = $issue->initiative;

        return $initiative === null ? null : [
            'id' => $initiative->id,
            'name' => $initiative->name,
            'status' => $initiative->status->label(),
            'url' => route('initiatives.show', $initiative->id),
        ];
    }
}

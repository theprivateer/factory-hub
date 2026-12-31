<?php

namespace App\Http\Resources;

use App\Models\Issue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An issue in the reply to making or changing it. It reads project, initiative, labels.group and parent.project.
 *
 * @property-read Issue $resource
 */
class ChangedIssueResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $issue = $this->resource;

        return [
            'id' => $issue->identifier(),
            'title' => $issue->title,
            'url' => route('issues.show', $issue->identifier()),
            'status' => $issue->status->label(),
            'status_type' => $issue->status->type()->value,
            'priority' => $issue->priority->label(),
            'labels' => IssueResource::labelsOf($issue),
            'initiative' => IssueResource::initiativeOf($issue),
            'parent' => $issue->parent === null ? null : (new IssueSummaryResource($issue->parent))->resolve(),
        ];
    }
}

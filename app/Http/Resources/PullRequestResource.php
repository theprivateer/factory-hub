<?php

namespace App\Http\Resources;

use App\Models\PullRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A GitHub pull request linked to an issue, loaded through Issue::pullRequests(), which says whether it fixes the issue.
 *
 * @property-read PullRequest $resource
 */
class PullRequestResource extends JsonResource
{
    /**
     * @return array{repo: string, number: int, title: string, state: string, url: string, fixes: bool}
     */
    public function toArray(Request $request): array
    {
        $pullRequest = $this->resource;

        return [
            'repo' => $pullRequest->repository_name,
            'number' => $pullRequest->number,
            'title' => $pullRequest->title,
            'state' => $pullRequest->state->value,
            'url' => $pullRequest->url,
            'fixes' => $pullRequest->fixesIssue(),
        ];
    }
}

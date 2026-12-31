<?php

namespace App\Http\Resources;

use App\Models\Issue;
use Illuminate\Http\Request;

/**
 * What CreateIssueWithLinks gives back. It reads what ChangedIssueResource does, and the reporter and both ends of the
 * links with their projects. The reporter is named only, never by address.
 */
class MadeIssueResource extends ChangedIssueResource
{
    public function __construct(Issue $issue, private bool $created, private bool $personAdded)
    {
        parent::__construct($issue);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'links' => IssueResource::linksOf($this->resource),
            'branch' => $this->resource->branchName(),
            'reporter' => ['name' => $this->resource->reporter->name],
            'created' => $this->created,
            'person_added' => $this->personAdded,
        ];
    }
}

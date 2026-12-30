<?php

namespace App\Http\Resources;

use App\Models\Issue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An issue in a list, or named from another. It reads the issue's project, so load that first.
 *
 * @property-read Issue $resource
 */
class IssueSummaryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->identifier(),
            'title' => $this->resource->title,
            'status' => $this->resource->status->label(),
            'status_type' => $this->resource->status->type()->value,
            'url' => route('issues.show', $this->resource->identifier()),
        ];
    }
}

<?php

namespace App\Http\Resources;

use App\Models\Label;
use Illuminate\Http\Request;

/**
 * An issue in a list of issues: its summary, with what a caller chooses by. It reads the issue's project and
 * labels.group, so load those first.
 */
class IssueListResource extends IssueSummaryResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'priority' => $this->resource->priority->label(),
            'labels' => $this->resource->labels->map(fn (Label $label): array => ['name' => $label->name, 'group' => $label->group?->name])->values()->all(),
            'created_at' => $this->resource->created_at?->toIso8601ZuluString(),
        ];
    }
}

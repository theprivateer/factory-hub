<?php

namespace App\Http\Resources;

use App\Models\Initiative;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An initiative in a list, without its description. It reads the project and the progress counts, so load those first.
 *
 * @property-read Initiative $resource
 */
class InitiativeSummaryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $initiative = $this->resource;

        return [
            'id' => $initiative->id,
            'name' => $initiative->name,
            'summary' => $initiative->summary,
            'status' => $initiative->status->label(),
            'project' => ['key' => $initiative->project->key, 'name' => $initiative->project->name],
            'done_percent' => $initiative->progress(),
            'url' => route('initiatives.show', $initiative->id),
            'updated_at' => $initiative->updated_at?->toImmutable()->utc()->toIso8601ZuluString(),
        ];
    }
}

<?php

namespace App\Http\Resources;

use App\Models\Initiative;
use App\Models\Upload;
use Illuminate\Http\Request;

/**
 * An initiative in full, without its issues, which come a page at a time. It also reads actor and
 * latestDescriptionVersion, so load those first.
 */
class InitiativeResource extends InitiativeSummaryResource
{
    /**
     * @param  array<string, Upload>  $uploads  the finished uploads the description names, by id
     */
    public function __construct(Initiative $initiative, private array $uploads)
    {
        parent::__construct($initiative);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $initiative = $this->resource;

        return [
            ...parent::toArray($request),
            'description' => $initiative->latestDescription(),
            'files' => FileResource::listFor($initiative->latestDescription(), $this->uploads),
            'created_at' => $initiative->created_at?->toImmutable()->utc()->toIso8601ZuluString(),
            'description_version' => $initiative->latestDescriptionVersion->version ?? 0,
            // Null when it's from before Hub kept who made it.
            'created_by' => $initiative->actor === null ? null : (new ActorResource($initiative->actor))->resolve(),
        ];
    }
}

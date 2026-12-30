<?php

namespace App\Http\Resources;

use App\Models\Initiative;
use App\Models\Upload;
use Illuminate\Http\Request;

/**
 * An initiative in full, without its issues, which come a page at a time.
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
        return [
            ...parent::toArray($request),
            'description' => $this->resource->description,
            'files' => FileResource::listFor($this->resource->description, $this->uploads),
            'created_at' => $this->resource->created_at?->toImmutable()->utc()->toIso8601ZuluString(),
        ];
    }
}

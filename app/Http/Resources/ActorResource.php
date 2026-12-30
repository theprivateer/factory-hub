<?php

namespace App\Http\Resources;

use App\Contracts\Actor;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Who did something: a person or a program, by name.
 *
 * @property-read Actor $resource
 */
class ActorResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'type' => $this->resource instanceof User ? 'person' : 'program',
            'name' => $this->resource->actorName(),
        ];
    }
}

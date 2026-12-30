<?php

namespace App\Http\Resources;

use App\Models\Comment;
use App\Models\Upload;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A comment. It reads the actor, so load that first.
 *
 * @property-read Comment $resource
 */
class CommentResource extends JsonResource
{
    /**
     * @param  array<string, Upload>  $uploads  the finished uploads the body names, by id
     */
    public function __construct(Comment $comment, private array $uploads)
    {
        parent::__construct($comment);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'author' => (new ActorResource($this->resource->actor))->resolve(),
            'created_at' => $this->resource->created_at?->toIso8601ZuluString(),
            'body' => $this->resource->body,
            'files' => FileResource::listFor($this->resource->body, $this->uploads),
        ];
    }
}

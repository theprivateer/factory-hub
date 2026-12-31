<?php

namespace App\Http\Resources;

use App\Actions\Uploads\StartedUpload;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A started upload: where to PUT its file, or, when it's finished already, its Markdown.
 *
 * @property-read StartedUpload $resource
 */
class StartedUploadResource extends JsonResource
{
    /**
     * @param  string|null  $commandPath  for a reply that has a command to run in a shell, the file's path to put in it
     */
    public function __construct(StartedUpload $started, private ?string $commandPath = null)
    {
        parent::__construct($started);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $started = $this->resource;
        $finished = $started->url === null;

        return [
            'id' => $started->upload->id,
            'name' => $started->upload->name,
            'finished' => $finished,
            'url' => $started->url,
            // An empty object, never an empty list.
            'headers' => (object) $started->headers,
            ...($this->commandPath === null ? [] : ['command' => $started->command($this->commandPath)]),
            'expires_at' => $started->expiresAt?->utc()->toIso8601ZuluString(),
            'markdown' => $finished ? $started->upload->markdown() : null,
        ];
    }
}

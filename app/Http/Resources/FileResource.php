<?php

namespace App\Http\Resources;

use App\Actions\Uploads\FindMentionedUploads;
use App\Models\Upload;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A finished upload. Its url takes a token or a signed-in person.
 *
 * @property-read Upload $resource
 */
class FileResource extends JsonResource
{
    /**
     * The files a text names, in the order they appear.
     *
     * @param  array<string, Upload>  $uploads  by id, from FindMentionedUploads
     * @return list<array<string, mixed>>
     */
    public static function listFor(?string $text, array $uploads): array
    {
        $files = [];

        foreach (FindMentionedUploads::idsIn((string) $text) as $id) {
            if (isset($uploads[$id])) {
                $files[] = (new self($uploads[$id]))->resolve();
            }
        }

        return $files;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            'mime_type' => $this->resource->mime_type,
            'size' => $this->resource->size,
            'url' => route('uploads.show', $this->resource->id),
        ];
    }
}

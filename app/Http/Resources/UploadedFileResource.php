<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

/**
 * A file just uploaded: as any finished upload, with how it goes into Markdown.
 */
class UploadedFileResource extends FileResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [...parent::toArray($request), 'markdown' => $this->resource->markdown()];
    }
}

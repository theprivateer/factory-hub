<?php

namespace App\Actions\Uploads;

use App\Models\Upload;
use Carbon\CarbonImmutable;

/**
 * What StartUpload gives back: the upload, and where to send its file. When the upload is already finished there's
 * nothing to send, so `url` and `expiresAt` are null and `headers` is empty.
 */
readonly class StartedUpload
{
    /**
     * @param  array<string, string>  $headers  The headers to send with the PUT, by name.
     */
    public function __construct(
        public Upload $upload,
        public ?string $url = null,
        public array $headers = [],
        public ?CarbonImmutable $expiresAt = null,
    ) {}
}

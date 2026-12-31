<?php

namespace App\Actions\Uploads;

use App\Models\Upload;
use Carbon\CarbonImmutable;
use Illuminate\Support\ProcessUtils;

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

    /**
     * The curl command that sends the file at a path, ready to run in a shell, or null with nothing to send. It carries no
     * token: the URL is signed.
     */
    public function command(string $path): ?string
    {
        if ($this->url === null) {
            return null;
        }

        // -g, or curl would read [ ] and { } in the file's path as patterns.
        $curl = ['curl', '-g', '-fT', ProcessUtils::escapeArgument($path)];

        foreach ($this->headers as $name => $value) {
            array_push($curl, '-H', ProcessUtils::escapeArgument("{$name}: {$value}"));
        }

        $curl[] = ProcessUtils::escapeArgument($this->url);

        return implode(' ', $curl);
    }
}

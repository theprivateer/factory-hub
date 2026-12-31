<?php

namespace App\Actions\Uploads;

/**
 * Reads how big an image is and what kind, for the four kinds shown to a model, when it goes on to its end (IsWholeImage).
 *
 * PHP's own reading tries every format it knows, whatever the file is called, and for compressed Flash it unzips the whole
 * file into memory. So the first bytes are looked at before it's asked.
 */
class ReadWholeImage
{
    public function __construct(private IsWholeImage $isWholeImage) {}

    /**
     * @return array{width: int, height: int, type: string}|null null when it isn't a whole PNG, JPEG, GIF or WebP
     */
    public function handle(#[\SensitiveParameter] string $bytes): ?array
    {
        if (! $this->startsAsAnImage($bytes)) {
            return null;
        }

        // It warns about some broken files, as well as returning false.
        $found = @getimagesizefromstring($bytes);

        if ($found === false || $found[0] < 1 || $found[1] < 1 || ! $this->isWholeImage->handle($bytes, $found['mime'])) {
            return null;
        }

        return ['width' => $found[0], 'height' => $found[1], 'type' => $found['mime']];
    }

    /**
     * As PHP tells these four apart, so nothing it would read as one of them is turned away.
     */
    private function startsAsAnImage(#[\SensitiveParameter] string $bytes): bool
    {
        return str_starts_with($bytes, "\x89PNG\r\n\x1a\n")
            || str_starts_with($bytes, "\xFF\xD8\xFF")
            || str_starts_with($bytes, 'GIF')
            || (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP');
    }
}

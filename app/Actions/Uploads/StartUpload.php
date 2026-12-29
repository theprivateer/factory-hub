<?php

namespace App\Actions\Uploads;

use App\Contracts\Actor;
use App\Models\Upload;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Normalizer;

/**
 * Starts an upload, by a person or a program: checks the file's name, size and SHA-256, and gives back a signed URL to
 * PUT the file to, straight to its disk. FinishUpload records it once it's there.
 *
 * The same actor, name, size and SHA-256 is the same file, and so the same upload: starting it again gives a new URL,
 * or none once it's finished.
 */
class StartUpload
{
    /**
     * @throws ValidationException with `name`, `size` or `sha256`
     */
    public function handle(Actor $actor, string $name, int $size, string $sha256): StartedUpload
    {
        $name = $this->tidyName($name);
        $sha256 = strtolower(trim($sha256));
        $extension = $name === null ? '' : $this->extension($name);

        $errors = array_filter([
            'name' => $this->nameRefusal($name),
            'size' => $size < 1 || $size > Upload::MAX_BYTES
                ? 'A file has to be between 1 byte and '.(Upload::MAX_BYTES / 1024 / 1024).' MB.'
                : null,
            'sha256' => preg_match('/\A[0-9a-f]{64}\z/', $sha256) !== 1
                ? "Give the file's SHA-256 as 64 hex characters, as `shasum -a 256` prints it."
                : null,
        ]);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $expiresAt = CarbonImmutable::now()->addMinutes(Upload::URL_MINUTES);
        $id = (new Upload)->newUniqueId();

        // When two start the same file at once, the unique index refuses one, which then reads the other's row. In an
        // open transaction the insert has a savepoint of its own, so Postgres carries on after the refusal.
        $upload = Upload::query()->firstOrCreate(
            [
                'actor_type' => $actor->getMorphClass(),
                'actor_id' => $actor->getKey(),
                'sha256' => $sha256,
                'size' => $size,
                'name' => $name,
            ],
            [
                'id' => $id,
                'path' => "uploads/{$id}.{$extension}",
                'mime_type' => Upload::TYPES[$extension],
                'expires_at' => $expiresAt,
            ],
        );

        if ($upload->finished_at !== null) {
            return new StartedUpload($upload);
        }

        if (! $upload->wasRecentlyCreated) {
            // Only while it's still unfinished: a finish may have committed since the row was read.
            $renewed = Upload::query()->whereKey($upload->id)->whereNull('finished_at')->update(['expires_at' => $expiresAt]);

            if ($renewed === 0) {
                $current = $upload->fresh();

                // With the row gone altogether, this starts it afresh.
                return $current === null ? $this->handle($actor, $name, $size, $sha256) : new StartedUpload($current);
            }

            $upload->forceFill(['expires_at' => $expiresAt])->syncOriginalAttribute('expires_at');
        }

        return $this->sign($upload, $expiresAt);
    }

    private function sign(Upload $upload, CarbonImmutable $expiresAt): StartedUpload
    {
        $checksHash = Upload::diskChecksHash();
        $options = $checksHash ? ['ChecksumSHA256' => base64_encode((string) hex2bin($upload->sha256))] : [];

        ['url' => $url, 'headers' => $signed] = Upload::disk()->temporaryUploadUrl($upload->putPath(), $expiresAt, $options);

        // A local disk needs no headers. A JSON Content-Type there would have Laravel read the whole file into memory.
        $headers = [];

        if ($checksHash) {
            // The checksum header is signed, so it has to be sent as given; Host is the client's own, and
            // Content-Type (not signed) is what R2 keeps the file as.
            $headers['Content-Type'] = $upload->mime_type;

            foreach ($signed as $header => $value) {
                if (strtolower((string) $header) !== 'host') {
                    $headers[(string) $header] = is_array($value) ? implode(', ', $value) : (string) $value;
                }
            }
        }

        return new StartedUpload($upload, $url, $headers, $expiresAt);
    }

    /**
     * The name trimmed and in one Unicode form, or null when it isn't valid UTF-8.
     */
    private function tidyName(string $name): ?string
    {
        if (! mb_check_encoding($name, 'UTF-8')) {
            return null;
        }

        return (string) Normalizer::normalize(trim($name), Normalizer::FORM_C);
    }

    /**
     * Why a tidied name is refused, or null when it isn't. The name is never part of a path, but it's shown and sent
     * with downloads later.
     */
    private function nameRefusal(?string $name): ?string
    {
        return match (true) {
            $name === null => "The file's name isn't valid UTF-8.",
            mb_strlen($name) > 255 => "A file's name can be 255 characters at most.",
            preg_match('#[/\\\\]#', $name) === 1 => "A file's name can't contain a slash or a backslash.",
            preg_match('/\p{Cc}/u', $name) === 1 => "A file's name can't contain control characters.",
            preg_match('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $name) === 1 => "A file's name can't contain characters that reverse the direction of text.",
            (int) strrpos($name, '.') === 0 || ! isset(Upload::TYPES[$this->extension($name)]) => 'A file needs a name ending in one of '.implode(', ', array_map(fn (string $extension): string => ".{$extension}", array_keys(Upload::TYPES))).'.',
            default => null,
        };
    }

    /**
     * What follows the last dot, in lower case. Not pathinfo(), which depends on the locale.
     */
    private function extension(string $name): string
    {
        $dot = strrpos($name, '.');

        return $dot === false ? '' : strtolower(substr($name, $dot + 1));
    }
}

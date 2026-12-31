<?php

namespace App\Actions\Uploads;

use App\Contracts\Actor;
use App\Models\Upload;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Stores a small file sent as base64, for a client that can't PUT it itself, and records it as a finished upload. The
 * name and type rules, and what counts as the same file, are StartUpload's.
 *
 * A file's contents are kept out of the trace of a logged error: arguments that hold them are marked sensitive, and the
 * disk is written to with traces keeping no arguments.
 *
 * Don't call it inside a transaction that may roll back: the record would go and the file stay.
 */
class StoreBase64File
{
    public function __construct(private StartUpload $startUpload, private ReadWholeImage $readWholeImage) {}

    /**
     * Both checks are for a file that may have been damaged on the way, and are made before anything is saved.
     *
     * @param  int|null  $size  how many bytes the file has, when the caller knows
     * @param  bool  $wholeImage  whether a file named as an image has to be one that goes on to its end
     *
     * @throws ValidationException with `name`, `content` or `size`
     */
    public function handle(Actor $actor, string $name, #[\SensitiveParameter] string $content, ?int $size = null, bool $wholeImage = false): Upload
    {
        $bytes = $this->decode($content);

        if ($size !== null && $size !== strlen($bytes)) {
            throw ValidationException::withMessages([
                'size' => "The size given is {$size} bytes, but the content decodes to ".strlen($bytes).'. Encode the file again and send all of it.',
            ]);
        }

        if ($wholeImage && $this->namesAnImage($name) && $this->readWholeImage->handle($bytes) === null) {
            throw $this->refused("This file is broken or cut short, or isn't the image its name says. Check the file and its name, then send all of it again.");
        }

        return $this->store($actor, $name, $bytes);
    }

    private function store(Actor $actor, string $name, #[\SensitiveParameter] string $bytes): Upload
    {
        // Saved unfinished first, so that whatever fails below, a record still points to the file.
        $upload = $this->startUpload->handle($actor, $name, strlen($bytes), hash('sha256', $bytes))->upload;

        if ($upload->finished_at !== null) {
            return $upload;
        }

        $stored = DB::transaction(function () use ($upload, $bytes): ?Upload {
            $locked = Upload::query()->whereKey($upload->id)->lockForUpdate()->first();

            if ($locked !== null && $locked->finished_at === null) {
                // Both disks throw on failure, but a disk set not to would only return false.
                if (! $this->write($locked, $bytes)) {
                    throw new RuntimeException("The file couldn't be written to the disk.");
                }

                $locked->forceFill(['finished_at' => now()])->save();
            }

            return $locked;
        });

        // With the row gone altogether, this starts it afresh.
        return $stored ?? $this->store($actor, $name, $bytes);
    }

    /**
     * The disk's own calls take the contents, and can't be marked sensitive. So an error thrown from inside them keeps no
     * arguments in its trace. It's still logged, with its message and every call.
     */
    private function write(Upload $upload, #[\SensitiveParameter] string $bytes): bool
    {
        $ignoresArguments = (string) ini_set('zend.exception_ignore_args', '1');

        try {
            return Upload::disk()->put($upload->path, $bytes, ['ContentType' => $upload->mime_type]) !== false;
        } finally {
            ini_set('zend.exception_ignore_args', $ignoresArguments);
        }
    }

    /**
     * Whether the name says it's an image, by the same ending StartUpload takes its type from.
     */
    private function namesAnImage(string $name): bool
    {
        return str_starts_with(Upload::TYPES[Upload::extensionOf(trim($name))] ?? '', 'image/');
    }

    /**
     * @throws ValidationException
     */
    private function decode(#[\SensitiveParameter] string $content): string
    {
        $tooBig = 'A file sent as base64 can be '.(Upload::BASE64_MAX_BYTES / 1024 / 1024).' MB at most. Use the three-step upload for this one: start the upload, send the file to the URL it gives, then finish it.';

        // Base64 is a third longer than the file, and may be wrapped. This only bounds what gets decoded.
        if (strlen($content) > 2 * Upload::BASE64_MAX_BYTES) {
            throw $this->refused($tooBig);
        }

        $bytes = base64_decode($content, strict: true);

        return match (true) {
            $bytes === false => throw $this->refused("The content isn't valid base64. Send only the file, encoded with the standard alphabet (+ and /) and no `data:` prefix."),
            $bytes === '' => throw $this->refused('The file is empty.'),
            strlen($bytes) > Upload::BASE64_MAX_BYTES => throw $this->refused($tooBig),
            default => $bytes,
        };
    }

    private function refused(string $message): ValidationException
    {
        return ValidationException::withMessages(['content' => $message]);
    }
}

<?php

namespace App\Actions\Uploads;

use App\Contracts\Actor;
use App\Models\Upload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Finishes an upload: checks the file has arrived whole and records it. Only whoever started it can, and to anyone else
 * there's no such upload. Finishing a finished upload changes nothing and checks nothing. Finishing after the URL has
 * expired is fine, when the file arrived in time.
 *
 * On a local disk the PUT goes aside (Upload::putPath), and finishing copies it into place and hashes the copy. On R2
 * the hash is signed into the upload URL, so only the size is checked.
 */
class FinishUpload
{
    /**
     * @throws ValidationException with `upload`
     */
    public function handle(Actor $actor, string $id): Upload
    {
        // Postgres fails the query, and with it the transaction, on anything that isn't a UUID.
        if (! Str::isUuid($id)) {
            throw $this->unknown();
        }

        return DB::transaction(function () use ($actor, $id): Upload {
            // Locked, so two finishes at once take turns.
            $upload = Upload::query()
                ->whereKey($id)
                ->where('actor_type', $actor->getMorphClass())
                ->where('actor_id', $actor->getKey())
                ->lockForUpdate()
                ->first() ?? throw $this->unknown();

            if ($upload->finished_at === null) {
                $this->takeIn($upload);
                $upload->forceFill(['finished_at' => now()])->save();
            }

            return $upload;
        });
    }

    /**
     * Check the file that was sent, and on a local disk put it in place.
     *
     * @throws ValidationException
     */
    private function takeIn(Upload $upload): void
    {
        $disk = Upload::disk();
        $sent = $upload->putPath();

        // fileExists() and not exists(), which also looks for a folder of that name with a second request to R2.
        if (! $disk->fileExists($sent)) {
            throw $this->refused("The file hasn't arrived yet. Send it to the upload URL, then finish again. If the URL has expired, start the upload again.");
        }

        $this->checkSize($upload, $disk->size($sent));

        if (Upload::diskChecksHash()) {
            return;
        }

        $disk->copy($sent, $upload->path);

        // The copy is what's kept, so it's what has to match: the URL may still be in use.
        clearstatcache();
        $size = $disk->size($upload->path);
        $matches = hash_file('sha256', $disk->path($upload->path)) === $upload->sha256;

        if ($size !== $upload->size || ! $matches) {
            $disk->delete($upload->path);
            $this->checkSize($upload, $size);

            throw $this->refused("The file sent doesn't match the SHA-256 given. Send the right file, then finish again.");
        }

        // Only once the record is saved, so that a rollback loses nothing.
        DB::afterCommit(fn () => $disk->delete($sent));
    }

    /**
     * @throws ValidationException
     */
    private function checkSize(Upload $upload, int $size): void
    {
        if ($size !== $upload->size) {
            throw $this->refused("The file hasn't arrived whole: {$size} bytes are there, not {$upload->size}. Send it again, then finish again.");
        }
    }

    private function unknown(): ValidationException
    {
        return $this->refused("There's no upload with that id. Start the upload again.");
    }

    private function refused(string $message): ValidationException
    {
        return ValidationException::withMessages(['upload' => $message]);
    }
}

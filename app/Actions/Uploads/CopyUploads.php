<?php

namespace App\Actions\Uploads;

use App\Models\Upload;
use Aws\Exception\AwsException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FileAttributes;
use RuntimeException;
use Throwable;

/**
 * Copies finished uploads between the files bucket and the backups bucket, where they're kept under `hub-files/`, adding
 * only what's missing. Nothing at the other end is ever deleted, moved or written over, whichever way the copy goes.
 * Unfinished uploads aren't copied: the database is the list, as on R2 they're in `uploads/` too.
 *
 * `hub-files/` is outside the folders of the backups themselves, so clearing, size limits and the daily check don't see it.
 */
class CopyUploads
{
    /** Where the copies are, on the backups disk. */
    public const string FOLDER = 'hub-files/';

    /** This many storage errors with no copy between them, and the run stops: a bucket is likely out of reach. */
    public const int MAX_ERRORS_IN_A_ROW = 10;

    /**
     * Why there's nothing to copy, or null when there is. It reads config alone: resolving a disk with a setting missing
     * would throw, and routes/console.php asks this for every Artisan command.
     */
    public static function whyOff(): ?string
    {
        if (config('filesystems.files.disk') !== 'files_r2') {
            return "FILES_DISK isn't files_r2.";
        }

        if (config('backup.backup.destination.disks') === []) {
            return 'BACKUP_DISK is empty.';
        }

        return null;
    }

    public static function isOn(): bool
    {
        return self::whyOff() === null;
    }

    /**
     * Copy what the backups bucket doesn't have yet. Only call it when isOn().
     *
     * @return array{copied: int, present: int, problems: array<string, string>, stoppedEarly: bool}
     */
    public function backUp(): array
    {
        return $this->copyMissing(Upload::disk(), '', 'files bucket', $this->backupsDisk(), self::FOLDER, 'backups bucket');
    }

    /**
     * Put back what the files bucket no longer has. Only call it when isOn().
     *
     * @return array{copied: int, present: int, problems: array<string, string>, stoppedEarly: bool}
     */
    public function restore(): array
    {
        return $this->copyMissing($this->backupsDisk(), self::FOLDER, 'backups bucket', Upload::disk(), '', 'files bucket');
    }

    private function backupsDisk(): FilesystemAdapter
    {
        return Storage::disk(config()->string('backup.backup.destination.disks.0'));
    }

    /**
     * @return array{copied: int, present: int, problems: array<string, string>, stoppedEarly: bool} problems by the
     *                                                                                               upload's path
     */
    private function copyMissing(FilesystemAdapter $from, string $fromFolder, string $fromName, FilesystemAdapter $to, string $toFolder, string $toName): array
    {
        // Noted before the listing, so that an upload finished while this runs waits for the next one.
        $startedAt = now();
        $sizes = $this->sizes($to, "{$toFolder}uploads");
        $result = ['copied' => 0, 'present' => 0, 'problems' => [], 'stoppedEarly' => false];
        $errorsInARow = 0;

        $uploads = Upload::query()
            ->select(['id', 'path', 'size', 'sha256', 'mime_type'])
            ->where('finished_at', '<', $startedAt)
            ->lazyById();

        foreach ($uploads as $upload) {
            $destination = $toFolder.$upload->path;

            if (array_key_exists($destination, $sizes)) {
                if ($sizes[$destination] === $upload->size) {
                    $result['present']++;
                } else {
                    $result['problems'][$upload->path] = "the file in the {$toName} is {$sizes[$destination]} bytes, not {$upload->size}, and was left as it is";
                }

                continue;
            }

            try {
                if ($this->copy($upload, $from, $fromFolder.$upload->path, $to, $destination)) {
                    $result['copied']++;
                    $errorsInARow = 0;
                } else {
                    $result['problems'][$upload->path] = "the file in the {$fromName} doesn't match its SHA-256, so it wasn't copied";
                }
            } catch (Throwable $exception) {
                // A bucket that isn't there is no missing file, though asking after the file would say it was.
                if ($this->errorCode($exception) !== 'NoSuchBucket' && $this->isMissing($from, $fromFolder.$upload->path)) {
                    $result['problems'][$upload->path] = "missing from the {$fromName}";

                    continue;
                }

                report($exception);
                $reason = $this->errorCode($exception) ?? class_basename($exception);
                $result['problems'][$upload->path] = "couldn't be copied ({$reason})";

                if (++$errorsInARow === self::MAX_ERRORS_IN_A_ROW) {
                    $result['stoppedEarly'] = true;

                    break;
                }
            }
        }

        return $result;
    }

    /**
     * What a disk already has under a folder. One listing, rather than a request for each upload.
     *
     * @return array<string, int|null> size by path
     */
    private function sizes(FilesystemAdapter $disk, string $folder): array
    {
        $sizes = [];

        foreach ($disk->getDriver()->listContents($folder, true) as $item) {
            if ($item instanceof FileAttributes) {
                $sizes[$item->path()] = $item->fileSize();
            }
        }

        return $sizes;
    }

    /**
     * Copy one file by way of a temporary one, as a download that's cut off can end early without an error. False, and
     * nothing written, when what arrived doesn't match the upload's SHA-256. Streams only, never a file's contents, so
     * that none can reach a logged trace.
     */
    private function copy(Upload $upload, FilesystemAdapter $from, string $source, FilesystemAdapter $to, string $destination): bool
    {
        $download = null;
        $temporary = tmpfile();

        try {
            // A disk that doesn't throw returns null or false instead.
            $download = $from->readStream($source);

            if ($temporary === false || $download === null || stream_copy_to_stream($download, $temporary) === false) {
                throw new RuntimeException("The file couldn't be downloaded: {$source}");
            }

            rewind($temporary);
            $hash = hash_init('sha256');
            hash_update_stream($hash, $temporary);

            if (hash_final($hash) !== $upload->sha256) {
                return false;
            }

            rewind($temporary);

            $written = $to->writeStream($destination, $temporary, [
                'ContentType' => $upload->mime_type,
                // One PUT: past 16 MB the SDK would otherwise send parts, which a run that's killed leaves behind.
                'mup_threshold' => Upload::MAX_BYTES + 1,
            ]);

            if ($written === false) {
                throw new RuntimeException("The file couldn't be written: {$destination}");
            }

            return true;
        } finally {
            foreach ([$download, $temporary] as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }
    }

    /**
     * Whether a file that couldn't be copied simply isn't there. When that can't be asked either, it may well be.
     */
    private function isMissing(FilesystemAdapter $disk, string $path): bool
    {
        try {
            return ! $disk->fileExists($path);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * R2's code for an error, such as AccessDenied, when it gave one. The whole message is only in the log.
     */
    private function errorCode(Throwable $exception): ?string
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof AwsException && $cause->getAwsErrorCode() !== null) {
                return $cause->getAwsErrorCode();
            }
        }

        return null;
    }
}

<?php

namespace App\Actions\Uploads;

use App\Models\Upload;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Deletes abandoned uploads: those still unfinished Upload::ABANDONED_DAYS after their URL expired, with any file sent
 * for them. A finished upload and its file are never touched. On a local disk it also deletes old files in `incoming/`
 * that no unfinished upload needs, such as one sent to a URL used again after finishing. Run daily (routes/console.php).
 *
 * One that fails is reported and left for the next run, and the rest are still cleared.
 */
class ClearAbandonedUploads
{
    public function handle(): void
    {
        $cutOff = CarbonImmutable::now()->subDays(Upload::ABANDONED_DAYS);

        $this->clearUploads($cutOff);

        // Only a local disk has `incoming/`: on R2 the PUT goes straight to where the file is kept.
        if (! Upload::diskChecksHash()) {
            $this->clearStrayFiles($cutOff);
        }
    }

    private function clearUploads(CarbonImmutable $cutOff): void
    {
        foreach ($this->abandoned($cutOff)->orderBy('id')->pluck('id') as $id) {
            try {
                DB::transaction(function () use ($id, $cutOff): void {
                    // Looked at again, and locked: it may have been finished or started again since the list was read.
                    $upload = $this->abandoned($cutOff)->whereKey($id)->lockForUpdate()->first();

                    if ($upload === null) {
                        return;
                    }

                    // The files go first, so that a run that dies here leaves a record for the next one to finish.
                    foreach (array_unique([$upload->putPath(), $upload->path]) as $path) {
                        Upload::disk()->delete($path);
                    }

                    $upload->delete();
                });
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /**
     * Needs no lock: ids are never reused and a finished upload never becomes unfinished, so a file that nothing needs
     * now is never needed later. The age test leaves alone a file being written.
     */
    private function clearStrayFiles(CarbonImmutable $cutOff): void
    {
        $disk = Upload::disk();

        // Only what's directly in `incoming/`.
        foreach ($disk->files('incoming') as $file) {
            try {
                if ($disk->lastModified($file) > $cutOff->getTimestamp()) {
                    continue;
                }

                // Matched by path, not id: Postgres fails on a file name that isn't a UUID.
                $needed = Upload::query()
                    ->whereNull('finished_at')
                    ->where('path', Str::replaceStart('incoming/', 'uploads/', $file))
                    ->exists();

                if (! $needed) {
                    $disk->delete($file);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /**
     * @return Builder<Upload>
     */
    private function abandoned(CarbonImmutable $cutOff): Builder
    {
        return Upload::query()->whereNull('finished_at')->where('expires_at', '<=', $cutOff);
    }
}

<?php

namespace App\Console\Commands;

use App\Actions\Uploads\CopyUploads;
use App\Console\Commands\Concerns\PrintsCopiedUploads;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;
use Spatie\Backup\Events\BackupHasFailed;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * The nightly copy of uploaded files into the backups bucket (docs/backups.md). Any problem makes it fail, and sends one
 * email: the package's own for a failed backup, which goes to BACKUP_MAIL_TO without the queue. Files are named by
 * path, never by the name they were given.
 */
#[Signature('upload:back-up')]
#[Description('Copy finished uploads that the backups bucket doesn\'t have yet')]
class BackUpUploadsCommand extends Command
{
    use PrintsCopiedUploads;

    /** How many problems the email names. */
    private const int NAMED = 20;

    public function handle(CopyUploads $copy): int
    {
        if (($why = CopyUploads::whyOff()) !== null) {
            $this->line("Nothing to copy: {$why}");

            return self::SUCCESS;
        }

        try {
            $result = $copy->backUp();
        } catch (Throwable $exception) {
            $this->components->error(OutputFormatter::escape($exception->getMessage()));

            // Wrapped, as the event takes an Exception alone, and a missing setting is a TypeError.
            return $this->emailFailure('before it finished: '.$exception->getMessage(), $exception);
        }

        $this->printCopied($result);

        if ($result['problems'] === []) {
            return self::SUCCESS;
        }

        return $this->emailFailure($this->summary($result));
    }

    /**
     * @param  array{copied: int, present: int, problems: array<string, string>, stoppedEarly: bool}  $result
     */
    private function summary(array $result): string
    {
        $named = collect($result['problems'])
            ->take(self::NAMED)
            ->map(fn (string $problem, string $path): string => "{$path}: {$problem}")
            ->implode('; ');
        $more = count($result['problems']) - self::NAMED;

        return implode(' ', array_filter([
            $this->counts($result),
            $result['stoppedEarly'] ? $this->stoppedEarly() : null,
            $named.($more > 0 ? "; and {$more} more" : '').'.',
        ]));
    }

    /**
     * Log the failure and email it. An email that can't be sent is logged too.
     */
    private function emailFailure(string $message, ?Throwable $previous = null): int
    {
        $exception = new RuntimeException("Copying uploaded files to the backups bucket failed: {$message}", previous: $previous);

        report($exception);
        // No disk or set name, which would add figures for the zips to the email.
        rescue(fn () => event(new BackupHasFailed($exception)));

        return self::FAILURE;
    }
}

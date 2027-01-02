<?php

namespace App\Console\Commands;

use App\Actions\Uploads\CopyUploads;
use App\Console\Commands\Concerns\PrintsCopiedUploads;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Puts uploaded files back into the files bucket from the nightly copy (docs/backups.md). It's run by hand, so it sends
 * no email. A file that's already there is never written over.
 */
#[Signature('upload:restore')]
#[Description('Put back uploaded files that the files bucket no longer has, from the backups bucket')]
class RestoreUploadsCommand extends Command
{
    use PrintsCopiedUploads;

    public function handle(CopyUploads $copy): int
    {
        if (($why = CopyUploads::whyOff()) !== null) {
            $this->components->error("Nothing was restored: {$why}");

            return self::FAILURE;
        }

        $result = $copy->restore();
        $this->printCopied($result);

        return $result['problems'] === [] ? self::SUCCESS : self::FAILURE;
    }
}

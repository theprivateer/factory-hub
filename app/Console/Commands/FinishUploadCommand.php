<?php

namespace App\Console\Commands;

use App\Actions\Uploads\FinishUpload;
use App\Console\Commands\Concerns\FindsRequestedActor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Records a file sent to the URL upload:start gave, once it's all there.
 */
#[Signature('upload:finish
    {upload : The upload\'s id, as upload:start printed it}
    {--person= : The email address of the person who started it; give this or --program}
    {--program= : The program that started it, such as "Factory"; give this or --person}')]
#[Description('Record an uploaded file once it has arrived')]
class FinishUploadCommand extends Command
{
    use FindsRequestedActor;

    public function handle(FinishUpload $finish): int
    {
        $actor = $this->requestedActor();

        if ($actor === null) {
            return self::FAILURE;
        }

        try {
            $upload = $finish->handle($actor, (string) $this->argument('upload'));
        } catch (ValidationException $e) {
            $this->components->error($e->validator->errors()->first());

            return self::FAILURE;
        }

        $this->line("Finished upload {$upload->id}.");
        $this->line('Use it in Markdown as:');
        // Raw, or the console would take <...> in the file's name for formatting.
        $this->output->writeln($upload->markdown(), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}

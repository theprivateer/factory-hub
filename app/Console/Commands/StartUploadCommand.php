<?php

namespace App\Console\Commands;

use App\Actions\Uploads\StartUpload;
use App\Console\Commands\Concerns\FindsRequestedActor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\ProcessUtils;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Starts uploading a file from the terminal and prints the curl command that sends it, for Phil or a script before the
 * API and MCP server exist. Then finish with upload:finish.
 */
#[Signature('upload:start
    {file : The path of the file to upload}
    {--person= : The email address of the person uploading it; give this or --program}
    {--program= : The program uploading it, such as "Factory"; give this or --person}')]
#[Description('Start uploading a file, and print the curl command that sends it')]
class StartUploadCommand extends Command
{
    use FindsRequestedActor;

    public function handle(StartUpload $start): int
    {
        $actor = $this->requestedActor();

        if ($actor === null) {
            return self::FAILURE;
        }

        $file = (string) $this->argument('file');

        if (! is_file($file) || ! is_readable($file)) {
            $this->components->error("There's no file that can be read at {$file}.");

            return self::FAILURE;
        }

        try {
            // Not basename(), which depends on the locale. hash_file() doesn't load the file into memory.
            $started = $start->handle($actor, Str::afterLast($file, '/'), (int) filesize($file), (string) hash_file('sha256', $file));
        } catch (ValidationException $e) {
            $this->components->error($e->validator->errors()->first());

            return self::FAILURE;
        }

        if ($started->url === null) {
            $this->line("Already uploaded as {$started->upload->id}. There's nothing to send.");
            $this->line('Use it in Markdown as:');
            // Raw, or the console would take <...> in the file's name for formatting.
            $this->output->writeln($started->upload->markdown(), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        // -g, or curl would read [ ] and { } in the file's path as patterns.
        $curl = ['curl', '-g', '-fT', ProcessUtils::escapeArgument($file)];

        foreach ($started->headers as $name => $value) {
            array_push($curl, '-H', ProcessUtils::escapeArgument("{$name}: {$value}"));
        }

        $curl[] = ProcessUtils::escapeArgument($started->url);

        $this->line("Upload {$started->upload->id}");
        $this->line("Send the file before {$started->expiresAt?->toIso8601String()}:");
        // Raw, or the console would take <...> in the file's path for formatting.
        $this->output->writeln(implode(' ', $curl), OutputInterface::OUTPUT_RAW);
        $this->line('Then run upload:finish with the id.');

        return self::SUCCESS;
    }
}

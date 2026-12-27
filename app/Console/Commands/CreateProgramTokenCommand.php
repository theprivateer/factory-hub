<?php

namespace App\Console\Commands;

use App\Actions\Programs\CreateProgramToken;
use App\Models\Program;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Makes a token a program signs in to the HTTP API and the MCP server with. It's printed once, and lasts a year.
 */
#[Signature('program:token {program : The program\'s name, such as "Factory"} {name : What the token is for, such as "Mac mini runner"}')]
#[Description('Create a token for a program, shown once')]
class CreateProgramTokenCommand extends Command
{
    public function handle(CreateProgramToken $create): int
    {
        $name = trim((string) $this->argument('program'));
        $program = Program::findByName($name);

        if ($program === null) {
            $this->components->error("There's no program called {$name}. Create one with program:create first.");

            return self::FAILURE;
        }

        try {
            $token = $create->handle($program, (string) $this->argument('name'));
        } catch (ValidationException $e) {
            $this->components->error($e->validator->errors()->first());

            return self::FAILURE;
        }

        $this->components->info("Here is {$program->name}'s token. It won't be shown again, and it lasts a year.");
        $this->line($token);

        return self::SUCCESS;
    }
}

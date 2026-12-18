<?php

namespace App\Console\Commands;

use App\Actions\Programs\CreateProgram;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Makes a program, such as the factory, that connects to Hub with tokens of its own (program:token).
 */
#[Signature('program:create {name : The program\'s name, such as "Factory"}')]
#[Description('Create a program that connects to Hub with tokens of its own')]
class CreateProgramCommand extends Command
{
    public function handle(CreateProgram $create): int
    {
        try {
            $program = $create->handle((string) $this->argument('name'));
        } catch (ValidationException $e) {
            $this->components->error($e->validator->errors()->first());

            return self::FAILURE;
        }

        $this->components->info("Created {$program->name}. Make it a token with program:token.");

        return self::SUCCESS;
    }
}

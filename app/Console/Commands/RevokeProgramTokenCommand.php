<?php

namespace App\Console\Commands;

use App\Actions\Programs\RevokeProgramToken;
use App\Models\Program;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Revokes a program's token by its name: it's refused from the very next request.
 */
#[Signature('program:revoke {program : The program\'s name, such as "Factory"} {name : The token\'s name, such as "Mac mini runner"}')]
#[Description('Revoke a program\'s token by its name: it\'s refused from then on')]
class RevokeProgramTokenCommand extends Command
{
    public function handle(RevokeProgramToken $revoke): int
    {
        $name = trim((string) $this->argument('program'));
        $program = Program::findByName($name);

        if ($program === null) {
            $this->components->error("There's no program called {$name}.");

            return self::FAILURE;
        }

        try {
            $token = $revoke->handle($program, (string) $this->argument('name'));
        } catch (ValidationException $e) {
            $this->components->error($e->validator->errors()->first());

            return self::FAILURE;
        }

        $this->components->info("Revoked {$program->name}'s token {$token->name}. Anything using it is refused from now on.");

        return self::SUCCESS;
    }
}

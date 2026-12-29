<?php

namespace App\Console\Commands\Concerns;

use App\Contracts\Actor;
use App\Models\Program;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * For a command with the options `--person` and `--program`, one of which says who is acting.
 *
 * @mixin Command
 */
trait FindsRequestedActor
{
    /**
     * Whoever --person or --program names, or null, having said why, when it isn't exactly one of them that exists.
     */
    private function requestedActor(): ?Actor
    {
        $email = $this->option('person');
        $programName = $this->option('program');

        if (($email === null) === ($programName === null)) {
            $this->components->error('Give exactly one of --person or --program.');

            return null;
        }

        if ($programName !== null) {
            $programName = trim((string) $programName);
            $program = Program::findByName($programName);

            if ($program === null) {
                $this->components->error("There's no program called {$programName}. Create one with program:create first.");
            }

            return $program;
        }

        $email = User::normaliseEmail((string) $email);
        $person = User::query()->where('email', $email)->first();

        if ($person === null) {
            $this->components->error("There's no person with the email address {$email}.");
        }

        return $person;
    }
}

<?php

namespace App\Actions\Programs;

use App\Models\Program;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\ClientRepository;
use RuntimeException;

/**
 * Makes a token a program signs in with, named for what uses it ("Mac mini runner"). It can do everything a token can
 * (the `*` scope), lasts a year (AppServiceProvider::configurePassport()), and is shown once: Hub keeps only its id.
 */
class CreateProgramToken
{
    public function __construct(private ClientRepository $clients, private RevokeProgramToken $revoke) {}

    /**
     * @return string The token, to show once.
     *
     * @throws ValidationException
     */
    public function handle(Program $program, string $name): string
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 60) {
            throw ValidationException::withMessages(['name' => 'Give the token a name of up to 60 characters, such as "Mac mini runner".']);
        }

        if ($this->revoke->live($program)->contains('name', $name)) {
            throw ValidationException::withMessages(['name' => "{$program->name} already has a token called {$name}."]);
        }

        try {
            $this->clients->personalAccessClient('programs');
        } catch (RuntimeException) {
            $this->clients->createPersonalAccessGrantClient('Hub programs', 'programs');
        }

        return $program->createToken($name, ['*'])->accessToken;
    }
}

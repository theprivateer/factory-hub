<?php

namespace App\Actions\Programs;

use App\Models\Program;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Token;
use RuntimeException;

/**
 * Makes a token a program signs in with, named for what uses it ("Mac mini runner"). It can do everything a token can
 * (the `*` scope), lasts a year (AppServiceProvider::configurePassport()), and is shown once: Hub keeps only its id.
 *
 * The program is locked until it's saved, so asking twice at the same moment can't make two tokens with one name. If the
 * token can't be signed, nothing is kept.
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
        // Postgres refuses null bytes.
        $name = trim(str_replace("\0", '', $name));

        if ($name === '' || mb_strlen($name) > 60) {
            throw ValidationException::withMessages(['name' => 'Give the token a name of up to 60 characters, such as "Mac mini runner".']);
        }

        return DB::transaction(function () use ($program, $name): string {
            Program::query()->whereKey($program->getKey())->lockForUpdate()->firstOrFail();

            if ($this->revoke->live($program)->contains(fn (Token $token): bool => $token->getAttribute('name') === $name)) {
                throw ValidationException::withMessages(['name' => "{$program->name} already has a token called {$name}."]);
            }

            try {
                $this->clients->personalAccessClient('programs');
            } catch (RuntimeException) {
                $this->clients->createPersonalAccessGrantClient('Hub programs', 'programs');
            }

            return $program->createToken($name, ['*'])->accessToken;
        });
    }
}

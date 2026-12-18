<?php

namespace App\Actions\Programs;

use App\Models\Program;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Token;
use RuntimeException;

/**
 * Revokes a program's token by its name. It's refused from the very next request, and its name can be used again.
 * Only tokens made for programs (CreateProgramToken) are ever matched, never a person's.
 */
class RevokeProgramToken
{
    public function __construct(private ClientRepository $clients) {}

    /**
     * @throws ValidationException
     */
    public function handle(Program $program, string $name): Token
    {
        $name = trim($name);
        $token = $this->live($program)->firstWhere('name', $name);

        if (! $token instanceof Token) {
            throw ValidationException::withMessages(['name' => "{$program->name} has no live token called {$name}."]);
        }

        $token->revoke();

        return $token;
    }

    /**
     * The program's tokens that haven't been revoked or run out, by name.
     *
     * @return Collection<int, Token>
     */
    public function live(Program $program): Collection
    {
        try {
            $client = $this->clients->personalAccessClient('programs');
        } catch (RuntimeException) {
            return new Collection;
        }

        return Token::query()
            ->where('user_id', $program->getKey())
            ->where('client_id', $client->getKey())
            ->where('revoked', false)
            ->where('expires_at', '>', now())
            ->orderBy('name')
            ->get();
    }
}

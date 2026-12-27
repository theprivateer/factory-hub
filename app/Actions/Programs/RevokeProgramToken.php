<?php

namespace App\Actions\Programs;

use App\Models\Program;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Token;

/**
 * Revokes a program's token by its name. It's refused from the very next request, and its name can be used again.
 * Only tokens made for programs (CreateProgramToken) are ever matched, never a person's.
 */
class RevokeProgramToken
{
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
     * The program's tokens that haven't been revoked or run out, by name. They come from any client whose provider is
     * `programs`, not only the latest one, so a token keeps being revocable by name while it can still sign in.
     *
     * @return Collection<int, Token>
     */
    public function live(Program $program): Collection
    {
        return $program->tokens()
            ->where('revoked', false)
            ->where('expires_at', '>', now())
            ->orderBy('name')
            ->get();
    }
}

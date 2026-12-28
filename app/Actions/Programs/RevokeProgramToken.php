<?php

namespace App\Actions\Programs;

use App\Models\Program;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Token;

/**
 * Revokes a program's token by its name, or by its id. It's refused from the very next request, and its name can be used
 * again. Only tokens made for programs (CreateProgramToken) are ever matched, never a person's.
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
     * Revoke a token by its id, for a page that lists them. Once one is revoked its name can be given to another, so a
     * page that's out of date would otherwise revoke the newer one.
     *
     * @throws ValidationException with `token`
     */
    public function byId(Program $program, string $tokenId): Token
    {
        $token = $this->live($program)->first(fn (Token $token): bool => $token->getKey() === $tokenId);

        if ($token === null) {
            throw ValidationException::withMessages(['token' => 'That token has already been revoked or has run out.']);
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
        return $this->onlyLive($program->tokens())->get();
    }

    /**
     * Narrow a program's tokens to those live() gives, such as when they're loaded with several programs. Their
     * `last_used_at` is made a date, which Passport's own model doesn't know about.
     *
     * @param  HasMany<Token, Program>  $tokens
     * @return HasMany<Token, Program>
     */
    public function onlyLive(HasMany $tokens): HasMany
    {
        return $tokens
            ->withCasts(['last_used_at' => 'datetime'])
            ->where('revoked', false)
            ->where('expires_at', '>', now())
            ->orderBy('name')
            ->orderBy('id');
    }
}
